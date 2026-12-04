<?php

namespace App\Services\Whatsapp;

use App\Contracts\DeliveryChannel;
use App\Models\AuthorityUserProfile;
use App\Models\CheckIn;
use App\Models\DocumentScan;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\WhatsappSendLog;
use App\Models\WhatsappSessionState;
use App\Services\Delivery\DeliveryChannelManager;
use App\Services\Subscription\PlanEntitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * MODULE PROVISOIRE — à retirer après homologation MI.
 * Voir PROMPT-CLAUDE-CODE-QAYED-AUTORITE.md
 *
 * Cœur métier du relais WhatsApp côté Laravel :
 *  - enfilage (un message par voyageur, non bloquant pour le check-in),
 *  - distribution FIFO au worker Node (un envoi à la fois),
 *  - planification des retries (backoff exponentiel) et abandon définitif,
 *  - renvoi manuel et fiche de test.
 *
 * Le worker Node ne fait qu'émettre : toute la logique reste ici, en PHP
 * testable. Le destinataire est porté par le job (colonne `recipient`) pour
 * que le futur passage au multi-destinataires ne touche que l'enfilage.
 */
class WhatsappOutboxService
{
    /** Fenêtre au-delà de laquelle une réclamation « bloquée » est reprise (worker crashé en plein envoi). */
    private const CLAIM_LOCK_SECONDS = 120;

    /**
     * Motif d'annulation de l'arriéré accumulé pendant le bannissement du
     * relais WhatsApp Web. Valeur stable : elle sert de filtre dans le journal
     * admin et dans le rapport CSV, pas seulement de texte d'affichage.
     */
    public const PRE_CUTOVER_REASON = 'pre_cutover_backlog';

    /**
     * Motif d'annulation d'une fiche en échec définitif qu'un administrateur a
     * choisi de ne pas relancer (bouton « Annuler les échecs »). Distinct de
     * PRE_CUTOVER_REASON : celui-ci vise l'arriéré antérieur à la bascule,
     * celui-ci une décision humaine ponctuelle sur des fiches déjà retentées.
     */
    public const ADMIN_DISMISSED_REASON = 'admin_dismissed';

    public function __construct(
        private WhatsappAlertService $alerts,
        private WhatsappCostRecorder $costs,
    ) {}

    /**
     * Canal de transmission actif (STRAT-07). Résolu à l'appel plutôt
     * qu'injecté : la config peut changer entre deux requêtes, et les tests
     * basculent de canal à la volée.
     */
    private function channel(): DeliveryChannel
    {
        return app(DeliveryChannelManager::class)->active();
    }

    public function enabled(): bool
    {
        // Délégué au canal — la condition est identique à celle d'avant pour
        // WhatsApp Web, mais chaque canal porte désormais la sienne.
        return $this->channel()->isConfigured();
    }

    /**
     * Enfile un message par voyageur du check-in. JAMAIS bloquant : toute erreur
     * est avalée et journalisée — un échec WhatsApp ne doit jamais gêner le check-in.
     *
     * @return int nombre de jobs enfilés
     */
    public function enqueueForCheckIn(CheckIn $checkIn): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        try {
            $checkIn->loadMissing(['hotel.organization', 'hotel.address', 'room', 'guests.documents']);

            // Le relais peut être coupé par pack ou par client (Admin > Abonnements).
            $org = $checkIn->hotel?->organization;
            if ($org && !PlanEntitlements::allows($org, 'whatsapp_relay')) {
                Log::info('[whatsapp] relais désactivé par le pack pour org '.$org->id.' — check-in '.$checkIn->id.' non enfilé.');

                return 0;
            }

            // Destinataires : agents assignés à l'établissement, sinon numéro global.
            $recipients = $this->recipientsForHotel($checkIn->hotel);

            // Voyageur principal d'abord, puis les accompagnants.
            $guests = $checkIn->guests
                ->sortByDesc(fn ($g) => (bool) ($g->pivot->is_primary ?? false))
                ->values();

            $count = 0;
            foreach ($guests as $guest) {
                // Une fiche par (voyageur × destinataire).
                foreach ($recipients as $recipient) {
                    // Garde-fou anti-doublon, identique à enqueueForGuest() : une
                    // fiche déjà journalisée pour ce couple (voyageur, destinataire)
                    // ne doit JAMAIS repartir. Sans lui, toute finalisation rejouée
                    // — retry après timeout, worker relancé, ou simplement une
                    // fiche ré-enfilée — renvoyait la fiche de police au poste.
                    $already = WhatsappSendLog::where('check_in_id', $checkIn->id)
                        ->where('guest_id', $guest->id)
                        ->where('recipient', $recipient)
                        ->exists();

                    if ($already) {
                        continue;
                    }

                    if ($this->createJob($checkIn, $guest, $recipient)) {
                        $count++;
                    }
                }
            }

            return $count;
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] enqueue failed for check-in '.$checkIn->id.': '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Enfile la fiche d'UN SEUL voyageur — cas d'un voyageur ajouté à un séjour
     * DÉJÀ finalisé (enqueueForCheckIn ne tourne qu'à la finalisation, donc sa
     * fiche ne partait jamais). Idempotent : ne fait rien si une fiche existe
     * déjà pour ce couple check-in/voyageur. JAMAIS bloquant, comme le reste.
     */
    public function enqueueForGuest(CheckIn $checkIn, Guest $guest): bool
    {
        if (!$this->enabled()) {
            return false;
        }

        try {
            // Rechargement explicite (et non loadMissing) : l'appelant vient
            // d'ajouter le voyageur, une relation déjà chargée serait périmée et
            // fausserait le choix de la photo (photoScanId compte les voyageurs).
            $checkIn->load(['hotel.organization', 'hotel.address', 'room', 'guests.documents']);

            $org = $checkIn->hotel?->organization;
            if ($org && !PlanEntitlements::allows($org, 'whatsapp_relay')) {
                Log::info('[whatsapp] relais désactivé par le pack pour org '.$org->id.' — voyageur '.$guest->id.' non enfilé.');

                return false;
            }

            $recipients = $this->recipientsForHotel($checkIn->hotel);
            $any = false;
            foreach ($recipients as $recipient) {
                // Garde-fou anti-doublon PAR destinataire : ne jamais renvoyer une
                // fiche déjà journalisée pour ce couple (voyageur, destinataire).
                $already = WhatsappSendLog::where('check_in_id', $checkIn->id)
                    ->where('guest_id', $guest->id)
                    ->where('recipient', $recipient)
                    ->exists();

                if ($already) {
                    continue;
                }

                if ($this->createJob($checkIn, $guest, $recipient)) {
                    $any = true;
                }
            }

            return $any;
        } catch (\Throwable $e) {
            Log::warning('[whatsapp] enqueue failed for guest '.$guest->id.' (check-in '.$checkIn->id.'): '.$e->getMessage());

            return false;
        }
    }

    /**
     * Crée la ligne de journal/file pour un voyageur.
     *
     * @return bool true si la fiche est réellement enfilée (identité présente)
     */
    private function createJob(CheckIn $checkIn, Guest $guest, string $recipient): bool
    {
        // Le jeton est tiré AVANT la création : il entre à la fois dans la
        // ligne et dans les variables du modèle, qui portent le suffixe du
        // bouton. Le générer après obligerait à réécrire les variables.
        $ficheToken = (string) Str::ulid();

        // Jamais de fiche police sans identité voyageur : on trace le
        // blocage dans le journal (cause visible côté admin) au lieu
        // d'envoyer une fiche « — » inutilisable.
        $hasIdentity = trim((string) $guest->first_name.(string) $guest->last_name) !== '';

        $job = WhatsappSendLog::create([
            'hotel_id' => $checkIn->hotel_id,
            'check_in_id' => $checkIn->id,
            'guest_id' => $guest->id,
            'scan_id' => $this->photoScanId($checkIn, $guest),
            'recipient' => $recipient,
            // La légende texte reste écrite quel que soit le canal : c'est ce
            // que lit l'écran admin, et c'est ce qui repart si l'on rebascule
            // sur le relais Web.
            'caption' => FicheFormatter::format($checkIn, $guest),
            'template_name' => (string) config('whatsapp.cloud.template.name'),
            'template_language' => (string) config('whatsapp.cloud.template.language'),
            'template_params' => FicheTemplate::params($checkIn, $guest, $ficheToken),
            'public_token' => $ficheToken,
            'channel' => $this->channel()->name(),
            'status' => $hasIdentity ? WhatsappSendLog::STATUS_PENDING : WhatsappSendLog::STATUS_CANCELLED,
            'last_error' => $hasIdentity ? null : 'Identité voyageur manquante (nom et prénom vides) — fiche bloquée avant envoi.',
            'next_attempt_at' => $hasIdentity ? now() : null,
            'queued_at' => now(),
        ]);

        /*
         * Rattachement au fil de discussion, dès l'enfilage et non à l'envoi :
         * une fiche bloquée ou en attente doit déjà être visible dans la boîte
         * de réception du destinataire. C'est précisément quand rien ne part
         * qu'on a besoin de voir ce qui aurait dû partir.
         *
         * Jamais bloquant, comme le reste de ce service.
         */
        app(WhatsappConversationService::class)->attachSendLog($job);

        return $hasIdentity;
    }

    /**
     * Destinataires WhatsApp (JID …@c.us) d'un établissement.
     *
     * Envoi direct : si le routage direct est actif ET que l'établissement a des
     * agents assignés qui reçoivent les fiches → on renvoie leurs numéros. Sinon
     * REPLI sur le numéro global (comportement historique). Ainsi un établissement
     * non configuré ne change pas, et on bascule établissement par établissement.
     *
     * @return array<int,string> liste de JID (jamais vide : au pire le global)
     */
    public function recipientsForHotel(?Hotel $hotel): array
    {
        $recipients = $this->channel()->recipientsFor($hotel);

        // Mode ombre : exerce le canal cible à blanc sur le même établissement
        // et journalise tout écart. Ne transmet rien, n'appelle pas le réseau,
        // et n'échoue jamais bruyamment.
        app(DeliveryChannelManager::class)
            ->compareRecipients($hotel, $recipients);

        return $recipients;
    }

    /** Numéro (chiffres internationaux) → adresse native du canal actif. */
    private function toJid(?string $number): ?string
    {
        return $this->channel()->formatRecipient($number);
    }

    /** Enfile une fiche factice [TEST] pour le bouton « message test » admin. */
    public function enqueueTest(?string $propertyName = null): ?WhatsappSendLog
    {
        if (!$this->enabled()) {
            return null;
        }

        // Le destinataire du test passe par le canal ACTIF : le numéro global
        // est stocké au format WhatsApp Web (« …@c.us ») et la Cloud API le
        // refuserait tel quel. Un bouton de test qui échoue pour cette raison
        // ferait conclure à une panne du canal.
        $recipient = $this->channel()->formatRecipient((string) config('whatsapp.recipient'));

        if ($recipient === null) {
            return null;
        }

        $ficheToken = (string) Str::ulid();

        $job = WhatsappSendLog::create([
            'hotel_id' => null,
            'recipient' => $recipient,
            'caption' => FicheFormatter::testFiche($propertyName),
            'template_name' => (string) config('whatsapp.cloud.template.name'),
            'template_language' => (string) config('whatsapp.cloud.template.language'),
            'template_params' => FicheTemplate::testParams($propertyName, $ficheToken),
            'public_token' => $ficheToken,
            'channel' => $this->channel()->name(),
            'status' => WhatsappSendLog::STATUS_PENDING,
            'is_test' => true,
            'next_attempt_at' => now(),
            'queued_at' => now(),
        ]);

        app(WhatsappConversationService::class)->attachSendLog($job);

        return $job;
    }

    /**
     * Réclame le prochain job dispatchable pour le worker Node (FIFO, un seul à
     * la fois). Renvoie null s'il n'y a rien à envoyer, si la session n'est pas
     * prête, si le module est en pause ou désactivé.
     */
    public function claimNextJob(): ?WhatsappSendLog
    {
        // `queueMayAdvance()` porte la même distinction pull/push que la
        // branche main écrivait ici : en PUSH il n'y a pas de session à
        // attendre, seulement la pause humaine.
        if (!$this->enabled() || !$this->queueMayAdvance()) {
            return null;
        }

        // Plafond HORAIRE (et montée en charge après appairage), venu des
        // garde-fous écrits après la restriction du 17/08. Appliqué ICI et pas
        // côté worker, parce qu'un worker qui redémarre repart avec un
        // compteur vierge — le seul endroit qui sache combien de messages sont
        // partis dans l'heure, c'est le journal.
        //
        // Il se cumule avec le plafond par MINUTE et par JOUR de
        // WhatsappSendingGuard : ils ne mesurent pas la même chose et se
        // complètent (rafale courte / usure quotidienne / réputation horaire).
        if (!$this->throttle()['allowed']) {
            return null;
        }

        return DB::transaction(function () {
            $staleBefore = now()->subSeconds(self::CLAIM_LOCK_SECONDS);

            $job = WhatsappSendLog::query()
                ->where('status', WhatsappSendLog::STATUS_PENDING)
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $staleBefore))
                ->orderBy('queued_at')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->first();

            if (!$job) {
                return null;
            }

            $job->update([
                'claimed_at' => now(),
                'attempts' => $job->attempts + 1,
            ]);

            return $job->fresh();
        });
    }

    /**
     * La file peut-elle avancer ?
     *
     * En PULL (WhatsApp Web), il faut une session appairée et prête. En PUSH
     * (Cloud API), il n'y a pas de session du tout : exiger « ready »
     * bloquerait la file à jamais, puisque plus aucun worker ne vient poser
     * cet état. Le bouton « pause » de l'administration, lui, reste souverain
     * dans les deux cas — c'est le seul frein d'urgence disponible.
     */
    private function queueMayAdvance(): bool
    {
        $state = WhatsappSessionState::current();

        return $this->channel()->supportsPush()
            ? !$state->paused
            : $state->canDispatch();
    }

    /**
     * Cadence et plafond en vigueur, tenant compte de la montée en charge.
     *
     * Une seule source pour trois consommateurs : la distribution
     * (claimNextJob), le worker (control) et l'écran d'admin (health) — sans
     * quoi l'administrateur verrait « 14 en attente » sans jamais comprendre
     * pourquoi rien ne part.
     *
     * @return array{allowed:bool, warmup:bool, sent_last_hour:int, max_per_hour:int, min_interval_seconds:int, next_slot_at:?Carbon}
     */
    public function throttle(?WhatsappSessionState $state = null): array
    {
        $state ??= WhatsappSessionState::current();
        $warmup = $state->inWarmup();

        $maxPerHour = (int) config($warmup ? 'whatsapp.warmup_max_per_hour' : 'whatsapp.max_per_hour', $warmup ? 6 : 30);
        $minInterval = (int) config($warmup ? 'whatsapp.warmup_min_interval_seconds' : 'whatsapp.min_interval_seconds', $warmup ? 120 : 45);

        $windowStart = now()->subHour();
        $recent = WhatsappSendLog::query()
            ->where('status', WhatsappSendLog::STATUS_SENT)
            ->where('sent_at', '>=', $windowStart)
            ->orderBy('sent_at');

        $sentLastHour = (clone $recent)->count();
        $allowed = $maxPerHour <= 0 || $sentLastHour < $maxPerHour;

        // Fenêtre GLISSANTE : la prochaine place se libère quand le plus ancien
        // envoi de la fenêtre en sort, pas au prochain top d'heure.
        $nextSlotAt = null;
        if (!$allowed) {
            $oldest = (clone $recent)->value('sent_at');
            $nextSlotAt = $oldest ? Carbon::parse($oldest)->addHour() : now()->addHour();
        }

        return [
            'allowed' => $allowed,
            'warmup' => $warmup,
            'sent_last_hour' => $sentLastHour,
            'max_per_hour' => $maxPerHour,
            'min_interval_seconds' => $minInterval,
            'next_slot_at' => $nextSlotAt,
        ];
    }

    /**
     * Disjoncteur : coupe le relais et alerte, après N refus d'affilée que le
     * worker n'impute PAS à sa page.
     *
     * La pause est écrite en base — donc durable, contrairement à la veille
     * interne du worker qui disparaît à son redémarrage. C'est délibéré : un
     * blocage de compte ne se dissipe pas parce qu'un conteneur a redémarré, et
     * reprendre les envois « au cas où » est exactement ce qui transforme une
     * restriction temporaire en bannissement définitif. La reprise reste un
     * geste humain (bouton « Reprendre »).
     *
     * @return bool false si le relais était déjà en pause (rien à faire, pas de
     *              seconde alerte)
     */
    public function tripCircuitBreaker(?string $reason): bool
    {
        $state = WhatsappSessionState::current();

        if ($state->paused) {
            return false;
        }

        $state->forceFill(['paused' => true])->save();

        // Les fiches réclamées mais jamais confirmées repartiraient au bout du
        // verrou de 120 s ; on les rend tout de suite à la file, à leur place
        // d'origine. Rien n'est perdu, rien ne double.
        WhatsappSendLog::query()
            ->where('status', WhatsappSendLog::STATUS_PENDING)
            ->whereNotNull('claimed_at')
            ->update(['claimed_at' => null]);

        Log::warning('[whatsapp] disjoncteur déclenché — relais mis en pause : '.$reason);
        $this->alerts->relayHalted($reason, $state);

        return true;
    }

    /**
     * L'envoi a été accepté.
     *
     * « Accepté » et non « reçu » : avec la Cloud API, un 200 signifie que Meta
     * prend le message en charge. La livraison réelle arrive ensuite par
     * webhook (delivered / read / failed) et alimente `delivery_status`.
     */
    public function markSent(WhatsappSendLog $job, ?string $messageId): void
    {
        $job->update([
            'status' => WhatsappSendLog::STATUS_SENT,
            'sent_at' => now(),
            'message_id_whatsapp' => $messageId,
            'channel' => $this->channel()->name(),
            'delivery_status' => WhatsappSendLog::DELIVERY_ACCEPTED,
            'claimed_at' => null,
            'last_error' => null,
            'error_code' => null,
        ]);

        /*
         * Registre de facturation. Aucun coût n'est compté ici : Meta ne
         * facture qu'à la LIVRAISON. Cette ligne existe pour que le
         * `delivered` qui arrivera par webhook — dans quelques secondes ou
         * quelques heures — sache à quel établissement et à quelle catégorie
         * l'imputer. Sans elle, la comptabilité aurait un montant sans client.
         */
        $this->costs->registerFicheSend($job, $messageId);

        // Le fil remonte en haut de la boîte de réception. L'aperçu ne porte
        // pas le nom du voyageur : la liste des fils est un écran de
        // supervision, pas une liste de personnes contrôlées.
        app(WhatsappConversationService::class)->touchOutbound($job);
    }

    /**
     * Échec d'une tentative. Applique le backoff, ou abandonne définitivement
     * (+ alerte admin) au-delà de 24 h.
     *
     * `$retryable = false` court-circuite le backoff : certaines erreurs de la
     * Cloud API ne changeront jamais d'issue (numéro sans compte WhatsApp,
     * modèle refusé, variables invalides). Les repasser en file 24 h durant ne
     * ferait que retarder de 24 h l'alerte qui aurait dû partir tout de suite,
     * sur un canal qui porte une obligation légale.
     */
    public function markFailed(WhatsappSendLog $job, ?string $error, bool $retryable = true, ?string $errorCode = null): void
    {
        /*
         * Âge EFFECTIF, et non âge au mur.
         *
         * Les 24 h sont un budget de tentatives : elles supposent que pendant
         * ces 24 h, la fiche a réellement été présentée à Meta. Le temps où le
         * canal ne pouvait rien émettre — modèle en attente d'approbation,
         * coupe-circuit tiré, pause imposée par Meta — n'est pas du temps de
         * tentative, et le compter revient à abandonner une fiche pour une
         * raison qui ne lui appartient pas. C'est exactement ce qui a produit
         * les « échecs définitifs » de l'incident.
         */
        $ageMinutes = app(WhatsappSendingGuard::class)
            ->effectiveAgeMinutes(Carbon::parse($job->queued_at));

        $maxAge = (int) config('whatsapp.max_age_minutes', 1440);

        if (!$retryable || $ageMinutes >= $maxAge) {
            $job->update([
                'status' => WhatsappSendLog::STATUS_FAILED,
                'last_error' => $error,
                'error_code' => $errorCode,
                'claimed_at' => null,
                'next_attempt_at' => null,
            ]);
            $this->alerts->jobPermanentlyFailed($job, $error);

            return;
        }

        $job->update([
            'status' => WhatsappSendLog::STATUS_PENDING,
            'last_error' => $error,
            'error_code' => $errorCode,
            'claimed_at' => null,
            'next_attempt_at' => $this->nextAttemptAt($job->attempts),
        ]);
    }

    /**
     * Rend l'entrée à la file SANS lui décompter la tentative.
     *
     * Réservé aux pannes de configuration du canal (132001) : la tentative n'a
     * rien éprouvé de cette fiche-là, elle a éprouvé le réglage. La compter
     * serait rapprocher de l'abandon une entrée qui n'a jamais été présentée
     * dans des conditions où elle pouvait aboutir — c'est ce mécanisme précis
     * qui a consommé les retries pendant que le modèle attendait Meta.
     *
     * L'erreur est tout de même consignée : le journal admin doit dire
     * pourquoi la fiche n'est pas partie, même quand ce n'est pas sa faute.
     */
    public function returnToQueue(WhatsappSendLog $job, ?string $error, ?string $errorCode = null): void
    {
        $job->update([
            'status' => WhatsappSendLog::STATUS_PENDING,
            'last_error' => $error,
            'error_code' => $errorCode,
            'claimed_at' => null,
            // Pas de backoff : ce n'est pas l'entrée qu'il faut faire patienter,
            // c'est le canal — et il l'est déjà, par la pause globale.
            'next_attempt_at' => null,
            'attempts' => max(0, (int) $job->attempts - 1),
        ]);
    }

    /**
     * Vide la file par le canal actif, quand celui-ci transmet lui-même.
     *
     * Un job = un couple (voyageur, destinataire). Chaque envoi est donc
     * indépendant : un destinataire injoignable ne doit pas empêcher les
     * autres de recevoir la fiche — d'où la boucle qui ENCAISSE l'échec et
     * poursuit, au lieu de s'interrompre à la première erreur.
     *
     * Bornée par `$max` : la commande tourne chaque minute et doit rendre la
     * main avant la suivante.
     *
     * @return array{sent: int, failed: int}
     */
    public function dispatchPending(int $max = 50): array
    {
        $channel = $this->channel();

        if (!$channel->supportsPush() || !$this->enabled()) {
            return ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'blocked' => null];
        }

        $guard = app(WhatsappSendingGuard::class);

        // Un seul contrôle complet en tête de boucle : inutile de recompter
        // l'arriéré à chaque fiche, et un refus doit se lire une fois, pas
        // cinquante.
        $blocked = $guard->blockingReason();

        /*
         * Le constat de capacité est consigné AVANT toute décision.
         *
         * C'est lui qui suspend l'horloge des 24 h : une file immobile parce
         * que le modèle n'est pas approuvé ne doit pas voir ses fiches vieillir
         * vers l'abandon. La ligne se ferme d'elle-même à la première passe qui
         * peut de nouveau émettre.
         */
        $guard->noteCapability($blocked);

        if ($blocked !== null) {
            Log::info('[whatsapp] envoi suspendu — '.$blocked);

            return ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'blocked' => $blocked];
        }

        $sent = 0;
        $failed = 0;
        $cancelled = 0;

        // Refus consécutifs imputables à NOUS (numéro refusé, message rejeté,
        // compte suspendu) — pas les incidents réseau, qui ne disent rien de
        // notre légitimité. Au-delà du seuil, le disjoncteur coupe le relais.
        $refusals = 0;
        $ceiling = (int) config('whatsapp.circuit_breaker_failures', 5);

        for ($i = 0; $i < $max; $i++) {
            // Budget de débit AVANT la réclamation : réclamer puis renoncer
            // consommerait une tentative sans qu'aucun envoi ait été tenté.
            if (!$guard->minuteBudgetAvailable()) {
                break;
            }

            if ($guard->dailyCapReached()) {
                $guard->noteDailyCapReached();
                break;
            }

            // Une pause a pu s'armer en cours de boucle (code de débit ou de
            // qualité renvoyé par Meta sur la fiche précédente).
            if ($guard->pausedUntil() !== null) {
                break;
            }

            $job = $this->claimNextJob();

            if ($job === null) {
                break;
            }

            if ($guard->isPreCutover($job)) {
                $this->cancelPreCutover($job);
                $cancelled++;

                continue;
            }

            /*
             * Cadence entre deux envois, avec gigue.
             *
             * Reprise du canal historique, et pas seulement par prudence : une
             * régularité à la milliseconde près est en soi une signature
             * d'automate, et la rafale est ce que les heuristiques anti-spam
             * repèrent en premier — canal officiel ou non.
             *
             * L'attente est AVANT l'envoi et seulement à partir du deuxième :
             * placée après, elle s'appliquait aussi au dernier envoi d'une file
             * vidée, immobilisant l'exécution pour rien.
             */
            if ($sent > 0) {
                usleep($this->pacingMicroseconds());
            }

            try {
                $result = $channel->send($job);
            } catch (\Throwable $e) {
                // Un bug d'adaptateur ne doit pas faire tomber la boucle et
                // bloquer avec elle toutes les fiches suivantes.
                Log::error('[whatsapp] envoi en exception pour le job '.$job->id.' : '.$e->getMessage());
                $this->markFailed($job, 'Exception a l\'envoi : '.$e->getMessage());
                $failed++;

                continue;
            }

            if ($result->success) {
                $this->markSent($job, $result->messageId);
                $sent++;
                $refusals = 0;

                continue;
            }

            $code = is_numeric($result->errorCode) ? (int) $result->errorCode : null;

            if (WhatsappCloudErrors::isConfiguration($code)) {
                /*
                 * Le canal est mal réglé — modèle pas (ou plus) approuvé, nom
                 * ou langue divergents. Ce n'est PAS l'échec de cette fiche :
                 * elle rentre en file intacte, sans tentative décomptée et
                 * sans horloge d'abandon qui tourne (le canal vient d'être mis
                 * en pause, donc consigné comme incapable).
                 *
                 * Une seule alerte, et on rend la main : présenter les fiches
                 * suivantes ne ferait que répéter la même panne.
                 */
                $this->returnToQueue($job, $result->error, $result->errorCode);
                $this->alerts->templateMisconfigured(
                    $code,
                    $result->error,
                    $job->template_name ?: (string) config('whatsapp.cloud.template.name'),
                    $job->template_language ?: (string) config('whatsapp.cloud.template.language'),
                );

                $guard->noteCapability($result->error ?? 'Modèle de message refusé par Meta.');

                break;
            }

            $this->markFailed($job, $result->error, $result->retryable, $result->errorCode);
            $failed++;

            if ($result->retryable) {
                // Réseau, 5xx, limitation : rien à conclure sur notre
                // légitimité. On rend la main sans incriminer le compte.
                break;
            }

            $refusals++;
            if ($ceiling > 0 && $refusals >= $ceiling) {
                // Plusieurs refus d'affilée alors que l'API répond : c'est la
                // signature d'une restriction de compte. Chaque tentative de
                // plus est une infraction supplémentaire — c'est ainsi qu'une
                // suspension de quelques heures devient un bannissement.
                $this->tripCircuitBreaker(
                    $refusals.' envois refusés d\'affilée par '.$channel->name()
                    .' — dernière erreur : '.$result->error
                );
                break;
            }

            if ($result->critical) {
                // Jeton révoqué, compte verrouillé, modèle suspendu : ce n'est
                // pas cette fiche qui a échoué, c'est le canal. Poursuivre la
                // boucle brûlerait toute la file sur la même panne.
                $this->alerts->channelDown($channel->name(), $result->error);
                break;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'cancelled' => $cancelled, 'blocked' => null];
    }

    /**
     * Plancher de cadence, augmenté d'une gigue aléatoire.
     *
     * La gigue n'est pas une coquetterie : un intervalle constant est une
     * empreinte d'automate aussi lisible qu'une rafale.
     */
    private function pacingMicroseconds(): int
    {
        $seconds = max(1, (int) $this->throttle()['min_interval_seconds']);
        $ratio = min(max((float) config('whatsapp.interval_jitter_ratio', 0.4), 0), 1);

        return (int) round(($seconds + mt_rand(0, 1000) / 1000 * $ratio * $seconds) * 1_000_000);
    }

    /**
     * Neutralise une fiche de l'arriéré antérieur à la bascule.
     *
     * Annulée, pas supprimée : la ligne reste consultable dans le journal
     * admin (compteur « Annulés »), avec un motif qui dit pourquoi. Sur un
     * canal qui porte une obligation légale, effacer la trace d'une fiche non
     * transmise serait pire que de ne pas l'avoir transmise.
     */
    public function cancelPreCutover(WhatsappSendLog $job): void
    {
        $job->update([
            'status' => WhatsappSendLog::STATUS_CANCELLED,
            'error_code' => self::PRE_CUTOVER_REASON,
            'last_error' => self::PRE_CUTOVER_REASON.' — fiche antérieure à la bascule Cloud API, '
                .'non transmise, annulée le '.now()->toDateTimeString().'.',
            'next_attempt_at' => null,
            'claimed_at' => null,
        ]);
    }

    /** Progression du cycle de vie côté Meta ; un état inconnu ne recule rien. */
    private static function deliveryRank(?string $status): int
    {
        return match ($status) {
            WhatsappSendLog::DELIVERY_ACCEPTED => 1,
            WhatsappSendLog::DELIVERY_SENT => 2,
            WhatsappSendLog::DELIVERY_DELIVERED => 3,
            WhatsappSendLog::DELIVERY_READ => 4,
            default => 0,
        };
    }

    /**
     * Accusé de réception du webhook Meta, corrélé par `wamid`.
     *
     * Ne touche PAS à `status` tant que la livraison n'échoue pas : l'envoi a
     * bien eu lieu, c'est la livraison qui progresse. Un échec de livraison,
     * lui, doit redevenir une fiche à traiter — sinon une fiche jamais reçue
     * resterait affichée « envoyée » dans le journal.
     */
    public function recordDeliveryUpdate(
        WhatsappSendLog $job,
        string $status,
        ?string $errorCode = null,
        ?string $errorTitle = null,
        bool $retryable = false,
    ): void {
        if ($status === WhatsappSendLog::DELIVERY_FAILED) {
            $job->update(['delivery_status' => WhatsappSendLog::DELIVERY_FAILED]);
            $this->markFailed(
                $job,
                'Livraison refusée par WhatsApp : '.($errorTitle ?? 'cause non précisée'),
                $retryable,
                $errorCode,
            );

            return;
        }

        // Meta ne garantit pas l'ordre d'arrivée des accusés de réception : un
        // « sent » retardataire peut suivre un « read ». Sans ce garde-fou,
        // une fiche lue redeviendrait « envoyée » dans le journal — un recul
        // que rien ne justifie.
        if (self::deliveryRank($status) < self::deliveryRank($job->delivery_status)) {
            return;
        }

        $updates = ['delivery_status' => $status];

        if ($status === WhatsappSendLog::DELIVERY_DELIVERED) {
            $updates['delivered_at'] = $job->delivered_at ?? now();
        }

        if ($status === WhatsappSendLog::DELIVERY_READ) {
            $updates['read_at'] = $job->read_at ?? now();
            $updates['delivered_at'] = $job->delivered_at ?? now();
        }

        /*
         * Livraison accusée sur une ligne qui n'est plus « sent » : un échec
         * (de livraison signalé avant, ou abandon après 24 h) a été consigné,
         * puis Meta confirme que le message est bien arrivé. La fiche EST
         * chez le destinataire : la laisser en failed afficherait un échec
         * qui n'existe pas (API partenaire), et la laisser en pending la
         * renverrait au poste en double à la prochaine reprise. last_error
         * est conservé : la trace de l'incident reste lisible.
         */
        if (in_array($status, [WhatsappSendLog::DELIVERY_DELIVERED, WhatsappSendLog::DELIVERY_READ], true)
            && $job->status !== WhatsappSendLog::STATUS_SENT) {
            $updates['status'] = WhatsappSendLog::STATUS_SENT;
            $updates['sent_at'] = $job->sent_at ?? now();
            $updates['next_attempt_at'] = null;
            $updates['claimed_at'] = null;
        }

        $job->update($updates);

        /*
         * Facturation. `delivered` est le SEUL événement que Meta facture ;
         * `sent` est un accusé d'acceptation et ne coûte rien.
         *
         * `read` compte aussi, et ce n'est pas une largesse : Meta ne
         * garantit pas l'ordre des accusés, un `read` peut arriver seul, et
         * un message lu a nécessairement été livré. Le double comptage est
         * écarté en aval — le registre ne se laisse compter qu'une fois par
         * wamid.
         */
        if (in_array($status, [WhatsappSendLog::DELIVERY_DELIVERED, WhatsappSendLog::DELIVERY_READ], true)
            && filled($job->message_id_whatsapp)) {
            $this->costs->recordDelivered((string) $job->message_id_whatsapp, $job);
        }
    }

    /**
     * Renvoi manuel depuis l'écran admin (bouton « Renvoyer »). Régénère la
     * fiche depuis les données à jour (l'hébergeur a pu corriger le nom du
     * voyageur depuis l'enfilage) et refuse de renvoyer sans identité.
     */
    public function resend(WhatsappSendLog $job): void
    {
        // Le renvoi manuel est le chemin par lequel l'arriéré repartirait le
        // plus facilement : un clic sur « Relancer tout » et plusieurs
        // centaines de fiches de séjours terminés partent vers des officiels.
        // Il est donc barré ici aussi, pas seulement dans la boucle d'envoi.
        if ($this->channel()->supportsPush() && app(WhatsappSendingGuard::class)->isPreCutover($job)) {
            $this->cancelPreCutover($job);

            return;
        }

        $updates = [
            'status' => WhatsappSendLog::STATUS_PENDING,
            'attempts' => 0,
            'last_error' => null,
            'error_code' => null,
            'delivery_status' => null,
            'delivered_at' => null,
            'read_at' => null,
            'message_id_whatsapp' => null,
            'claimed_at' => null,
            'sent_at' => null,
            'next_attempt_at' => now(),
            'queued_at' => now(),
        ];

        if ($job->check_in_id && $job->guest_id) {
            $checkIn = CheckIn::with(['hotel.address', 'room', 'guests.documents'])->find($job->check_in_id);
            $guest = $checkIn?->guests->firstWhere('id', $job->guest_id);

            if ($checkIn && $guest) {
                if (trim((string) $guest->first_name.(string) $guest->last_name) === '') {
                    $job->update([
                        'status' => WhatsappSendLog::STATUS_CANCELLED,
                        'last_error' => 'Identité voyageur manquante (nom et prénom vides) — fiche bloquée avant envoi.',
                        'next_attempt_at' => null,
                    ]);

                    return;
                }
                $updates['caption'] = FicheFormatter::format($checkIn, $guest);
                // Les variables du modèle sont régénérées avec la légende, et
                // pour la même raison : c'est la fiche CORRIGÉE qui doit
                // repartir, pas celle figée à l'enfilage.
                // Le jeton NE CHANGE PAS au renvoi : un lien stable qui se
                // périmerait au premier renvoi ne serait pas un lien stable.
                $updates['template_params'] = FicheTemplate::params($checkIn, $guest, $job->publicToken());
                $updates['template_name'] = (string) config('whatsapp.cloud.template.name');
                $updates['template_language'] = (string) config('whatsapp.cloud.template.language');
                $updates['scan_id'] = $job->scan_id ?? $this->photoScanId($checkIn, $guest);
            }
        }

        $job->update($updates);
    }

    /**
     * Renvoi groupé (bouton « Relancer tout ») : remet en file tous les envois
     * échoués. Renvoie le nombre de fiches relancées.
     */
    public function resendAllFailed(): int
    {
        return $this->requeueStuck();
    }

    /**
     * Abandon groupé (bouton « Annuler les échecs ») : marque « annulées »
     * toutes les fiches en échec définitif qu'un administrateur choisit de ne
     * PAS relancer — même geste que `cancelPreCutover()`, décision humaine
     * ponctuelle en plus de l'automatisme de bascule.
     *
     * Annulées, pas supprimées : la ligne reste consultable dans le journal
     * admin (compteur « Annulés »), avec un motif qui dit pourquoi. Sur un
     * canal qui porte une obligation légale, effacer la trace d'une fiche non
     * transmise serait pire que de ne pas l'avoir transmise.
     *
     * Renvoie le nombre de fiches annulées.
     */
    public function dismissAllFailed(): int
    {
        $dismissed = 0;

        WhatsappSendLog::query()
            ->where('status', WhatsappSendLog::STATUS_FAILED)
            ->chunkById(200, function ($jobs) use (&$dismissed) {
                foreach ($jobs as $job) {
                    $job->update([
                        'status' => WhatsappSendLog::STATUS_CANCELLED,
                        'error_code' => self::ADMIN_DISMISSED_REASON,
                        'last_error' => self::ADMIN_DISMISSED_REASON.' — annulée manuellement par un '
                            .'administrateur depuis l\'écran WhatsApp le '.now()->toDateTimeString().'.',
                        'next_attempt_at' => null,
                        'claimed_at' => null,
                    ]);
                    $dismissed++;
                }
            });

        return $dismissed;
    }

    /**
     * Nombre de fiches que « Renvoyer tout » remettrait en tête de file.
     *
     * Deux familles, et la seconde manquait : les `failed` (retries épuisés),
     * mais AUSSI les `pending` dont la prochaine tentative est repoussée par le
     * backoff (jusqu'à 4 h). Après une panne réparée — session ré-appairée,
     * worker recyclé — ces fiches-là sont prêtes à partir, mais plus rien dans
     * l'admin ne pouvait les toucher : le bouton ne visait que `failed` et la
     * ligne « en attente » n'offre pas de « Renvoyer ». L'exploitant n'avait
     * plus qu'à attendre le backoff, sans le savoir.
     */
    /**
     * Fiches que Meta a ACCEPTEES et dont la livraison n'est jamais venue.
     *
     * Un 200 de Meta porte un accuse d'ACCEPTATION : « je m'en charge », rien
     * de plus. La livraison arrive ensuite par webhook — ou n'arrive jamais :
     * numero mort, compte supprime, appareil eteint jusqu'a l'expiration du
     * message chez Meta, webhook definitivement perdu.
     *
     * Rien ne regardait cet etat. `stuckCount()` compte les `failed` et les
     * `pending` en attente de backoff ; l'ecran d'administration range ces
     * fiches-la sous « envoyees », c'est-a-dire parmi les SUCCES. Sur un canal
     * qui porte une obligation legale de declaration, le systeme affichait donc
     * un succes pour une fiche que le poste de police n'a jamais recue, et
     * personne ne pouvait s'en apercevoir.
     *
     * On ne garantit pas la livraison — elle ne depend pas de nous. On refuse
     * seulement que son absence prolongee reste silencieuse.
     *
     * Les fiches de TEST sont exclues : elles ne portent aucune obligation, et
     * les compter brouillerait le signal.
     */
    public function undeliveredCount(?int $minutes = null): int
    {
        return $this->undeliveredQuery($minutes)->count();
    }

    /** @return Builder<WhatsappSendLog> */
    public function undeliveredQuery(?int $minutes = null): Builder
    {
        $minutes ??= (int) config('whatsapp.undelivered_alert_minutes', 60);

        return WhatsappSendLog::query()
            ->where('status', WhatsappSendLog::STATUS_SENT)
            ->where('is_test', false)
            ->whereNotNull('sent_at')
            ->where('sent_at', '<=', now()->subMinutes($minutes))
            // `failed` a deja son chemin (markFailed + alerte) : le recompter
            // ici doublerait le signal. `delivered` et `read` sont des succes.
            ->whereNotIn('delivery_status', [
                WhatsappSendLog::DELIVERY_DELIVERED,
                WhatsappSendLog::DELIVERY_READ,
                WhatsappSendLog::DELIVERY_FAILED,
            ]);
    }

    /**
     * Qui est bloqué, regroupé par destinataire — pas juste combien.
     *
     * L'alerte « fiches jamais livrées » disait un nombre et laissait
     * l'administrateur rouvrir le journal WhatsApp, filtrer par « Envoyé » et
     * repérer à la main la ligne figée : plusieurs minutes de recherche, à
     * chaque email, pour une information que le système connaît déjà.
     *
     * Même résolution JID → agent que le journal (`WhatsappAdminController`) :
     * un numéro qui correspond à un agent autorité identifie qui n'a rien
     * reçu ; sinon on retombe sur le numéro global s'il correspond, ou sur le
     * numéro brut. Aucune identité de VOYAGEUR n'y figure — seulement le
     * destinataire police/agent, qui est une donnée d'exploitation.
     *
     * @return Collection<int, array{number: string, name: ?string, org: ?string, count: int, oldest_sent_at: ?Carbon}>
     */
    public function undeliveredRecipients(?int $minutes = null): Collection
    {
        $logs = $this->undeliveredQuery($minutes)->get(['recipient', 'sent_at']);

        $profilesByNumber = AuthorityUserProfile::whereNotNull('whatsapp_number')
            ->with(['user:id,first_name,last_name', 'organization:id,name'])
            ->get()
            ->keyBy(fn ($p) => preg_replace('/\D+/', '', (string) $p->whatsapp_number));

        $globalNumber = preg_replace('/\D+/', '', (string) config('whatsapp.recipient'));

        return $logs
            ->map(function (WhatsappSendLog $log) use ($profilesByNumber, $globalNumber) {
                $digits = preg_replace('/\D+/', '', (string) str_replace('@c.us', '', (string) $log->recipient));
                $prof = $profilesByNumber[$digits] ?? null;
                $name = $prof
                    ? trim(((string) $prof->user?->first_name).' '.((string) $prof->user?->last_name))
                    : ($digits !== '' && $digits === $globalNumber ? 'Numéro global' : null);

                return [
                    'number' => $digits ?: '—',
                    'name' => $name ?: null,
                    'org' => $prof?->organization?->name,
                    'sent_at' => $log->sent_at,
                ];
            })
            ->groupBy('number')
            ->map(fn (Collection $group) => [
                'number' => $group->first()['number'],
                'name' => $group->first()['name'],
                'org' => $group->first()['org'],
                'count' => $group->count(),
                'oldest_sent_at' => $group->min('sent_at'),
            ])
            ->sortByDesc('count')
            ->values();
    }

    public function stuckCount(): int
    {
        return $this->stuckQuery()->count();
    }

    /**
     * Remet en tête de file tout ce qui est bloqué : `failed` relancées, et
     * `pending` en attente de backoff dont l'échéance est ramenée à maintenant.
     *
     * @return int nombre de fiches débloquées
     */
    public function requeueStuck(): int
    {
        $jobs = $this->stuckQuery()->get();
        foreach ($jobs as $job) {
            $this->resend($job);
        }

        return $jobs->count();
    }

    private function stuckQuery(): Builder
    {
        return WhatsappSendLog::query()
            // Jamais relancer un envoi dont la livraison a été accusée : ce
            // serait une seconde fiche au poste pour le même voyageur.
            ->where(fn ($q) => $q->whereNull('delivery_status')
                ->orWhereNotIn('delivery_status', [WhatsappSendLog::DELIVERY_DELIVERED, WhatsappSendLog::DELIVERY_READ]))
            ->where(function ($q) {
            $q->where('status', WhatsappSendLog::STATUS_FAILED)
                ->orWhere(fn ($p) => $p
                    ->where('status', WhatsappSendLog::STATUS_PENDING)
                    ->whereNotNull('next_attempt_at')
                    ->where('next_attempt_at', '>', now()));
        });
    }

    /** Backoff exponentiel : 1 min, 5 min, 15 min, 1 h, puis toutes les 4 h. */
    private function nextAttemptAt(int $attempts): Carbon
    {
        $schedule = config('whatsapp.retry_schedule_minutes', [1, 5, 15, 60, 240]);
        $index = min(max($attempts - 1, 0), count($schedule) - 1);

        return now()->addMinutes((int) $schedule[$index]);
    }

    /** Scan (photo) le plus récent de ce voyageur pour ce check-in. */
    /**
     * Photo (scan) à joindre à la fiche de ce voyageur.
     *
     * Le scan est rattaché au check-in mais PAS toujours au voyageur : le
     * document est scanné avant la création du voyageur, donc guest_id est
     * souvent null sur document_scans. On procède donc ainsi :
     *  1. scan explicitement lié à ce voyageur (guest_id renseigné) ;
     *  2. sinon, si le check-in n'a qu'UN voyageur, le scan du check-in lui
     *     appartient sans ambiguïté → on le joint ;
     *  3. en multi-voyageurs sans lien scan→voyageur, on ne joint pas de photo
     *     (mieux vaut pas de photo qu'un mauvais document sur une fiche police).
     */
    private function photoScanId(CheckIn $checkIn, Guest $guest): ?string
    {
        // Résolution partagée avec l'export PDF (DocumentScan::forFiche) : les
        // deux canaux doivent joindre exactement la même pièce.
        return DocumentScan::forFiche($checkIn, $guest)?->id;
    }
}
