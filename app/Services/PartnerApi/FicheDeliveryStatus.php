<?php

namespace App\Services\PartnerApi;

use App\Models\CheckIn;
use App\Models\Organization;
use App\Models\WhatsappSendLog;
use App\Services\Subscription\PlanEntitlements;
use App\Services\Whatsapp\WhatsappOutboxService;
use Illuminate\Support\Collection;

/**
 * v1.2 — statut d'envoi d'une fiche à l'autorité, tel que l'API publique
 * l'expose (`delivery_status`), et `authority_status` qui en découle. Dérivés
 * du SEUL circuit de transmission existant : le journal `whatsapp_send_log`
 * (une ligne par couple voyageur × destinataire, alimentée par
 * WhatsappOutboxService quel que soit le canal actif, Web ou Cloud API).
 *
 * 1.2.1 — l'agrégation se fait PAR VOYAGEUR, et un envoi compte comme
 * transmis dès qu'il a été accepté par le canal (status sent) OU que le canal
 * a accusé sa livraison (delivery_status delivered / read), même si la ligne
 * porte encore un statut d'échec. Avant 1.2.1, un seul envoi failed/cancelled
 * suffisait à mettre la fiche en `failed` alors qu'un autre envoi du même
 * voyageur (autre destinataire) ou le même envoi (accusé de livraison arrivé
 * après l'abandon) avait atteint l'autorité — d'où des fiches à la fois
 * `authority_status = relayed` et `delivery_status = failed`.
 *
 * Valeurs de delivery_status :
 *  - not_applicable : fiche en mode test (clé qyd_test_, jamais transmise),
 *                     brouillon (rien n'est transmis avant validation), séjour
 *                     annulé ou non venu sans aucun envoi, ou module d'envoi
 *                     inactif (canal non configuré, relais coupé par le pack de
 *                     l'hébergeur) sans aucun envoi journalisé ;
 *  - sent           : CHAQUE voyageur a au moins un envoi transmis ;
 *  - failed         : au moins un voyageur n'a AUCUN envoi transmis ni en
 *                     cours, et au moins un envoi en échec DÉFINITIF (status
 *                     failed, ou cancelled : fiche bloquée avant envoi,
 *                     arriéré annulé, échec abandonné par un administrateur) ;
 *  - pending        : sinon (un voyageur attend encore un envoi en file / en
 *                     reprise), ou fiche validée dont aucun envoi n'est encore
 *                     journalisé alors que le module est actif.
 *
 * authority_status (champ historique) suit la même agrégation, pour ne
 * jamais contredire delivery_status : relayed ⇔ sent, unavailable ⇔ failed,
 * pending sinon (y compris quand aucun envoi n'existe).
 *
 * « sent » n'est PAS un accusé de réception gouvernemental : c'est
 * l'acceptation par le canal de transmission. Un échec de livraison signalé
 * ensuite par le canal repasse l'envoi en reprise ou en échec, et le statut
 * agrégé suit ; un renvoi réussi fait repasser une fiche `failed` à `sent`.
 */
class FicheDeliveryStatus
{
    public const SENT = 'sent';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    public const NOT_APPLICABLE = 'not_applicable';

    public const AUTHORITY_PENDING = 'pending';

    public const AUTHORITY_RELAYED = 'relayed';

    public const AUTHORITY_UNAVAILABLE = 'unavailable';

    /** @var array<string, bool> relais actif, par organisation (cache de requête) */
    private array $relayByOrg = [];

    public function __construct(private WhatsappOutboxService $outbox) {}

    public function forCheckIn(CheckIn $checkIn): string
    {
        return $this->forCheckIns(collect([$checkIn]))[$checkIn->id];
    }

    /**
     * authority_status, aligné sur delivery_status (voir l'en-tête).
     */
    public function authorityStatusFor(CheckIn $checkIn): string
    {
        $logs = $this->logsFor([$checkIn->id])->get($checkIn->id, collect());

        if ($logs->isEmpty()) {
            return self::AUTHORITY_PENDING;
        }

        return match (self::aggregateLogs($logs)) {
            self::SENT => self::AUTHORITY_RELAYED,
            self::FAILED => self::AUTHORITY_UNAVAILABLE,
            default => self::AUTHORITY_PENDING,
        };
    }

    /**
     * Calcul groupé (une seule requête sur le journal) pour une page de liste.
     *
     * @param  Collection<int, CheckIn>  $checkIns
     * @return array<string, string> check_in_id => delivery_status
     */
    public function forCheckIns(Collection $checkIns): array
    {
        $ids = $checkIns->pluck('id')->filter()->values()->all();

        $logsByCheckIn = $this->logsFor($ids);

        $result = [];

        foreach ($checkIns as $checkIn) {
            $result[$checkIn->id] = $this->resolve($checkIn, $logsByCheckIn->get($checkIn->id, collect()));
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $ids
     * @return Collection<string, Collection<int, WhatsappSendLog>>
     */
    private function logsFor(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return WhatsappSendLog::query()
            ->whereIn('check_in_id', $ids)
            ->where('is_test', false)
            ->get(['id', 'check_in_id', 'guest_id', 'status', 'delivery_status'])
            ->groupBy('check_in_id');
    }

    /** @param  Collection<int, WhatsappSendLog>  $logs */
    private function resolve(CheckIn $checkIn, Collection $logs): string
    {
        if ((bool) ($checkIn->metadata['test_mode'] ?? false) || $checkIn->status === 'draft') {
            return self::NOT_APPLICABLE;
        }

        if ($logs->isNotEmpty()) {
            return self::aggregateLogs($logs);
        }

        // Aucun envoi journalisé.
        if (! in_array($checkIn->status, ['active', 'completed'], true)) {
            return self::NOT_APPLICABLE;
        }

        return $this->relayActiveFor($checkIn) ? self::PENDING : self::NOT_APPLICABLE;
    }

    /**
     * Un envoi a-t-il atteint le canal de transmission ? Accepté (sent), ou
     * livraison accusée par le canal (delivered / read) — ce second cas
     * couvre la ligne abandonnée en failed dont l'accusé de livraison est
     * arrivé ensuite : la fiche est bel et bien arrivée.
     */
    public static function isTransmitted(?string $status, ?string $deliveryStatus): bool
    {
        return $status === WhatsappSendLog::STATUS_SENT
            || in_array($deliveryStatus, [WhatsappSendLog::DELIVERY_DELIVERED, WhatsappSendLog::DELIVERY_READ], true);
    }

    /**
     * Agrégation des envois d'une fiche : par voyageur (un voyageur est
     * transmis dès qu'un de ses envois l'est, quel que soit le destinataire),
     * puis sur la fiche (un voyageur en échec définitif l'emporte, puis un
     * voyageur en attente, sinon tout est parti).
     *
     * @param  iterable<int, WhatsappSendLog|array{guest_id?: ?string, status: string, delivery_status?: ?string}>  $logs
     */
    public static function aggregateLogs(iterable $logs): string
    {
        $byGuest = [];

        foreach ($logs as $i => $log) {
            $guestId = data_get($log, 'guest_id');
            // Ligne sans voyageur (ne devrait pas exister pour une fiche) :
            // évaluée seule, jamais fondue avec un voyageur réel.
            $key = $guestId !== null ? 'g:'.$guestId : 'row:'.(data_get($log, 'id') ?? $i);
            $byGuest[$key][] = [
                'status' => data_get($log, 'status'),
                'delivery_status' => data_get($log, 'delivery_status'),
            ];
        }

        if ($byGuest === []) {
            return self::PENDING;
        }

        $anyFailed = false;
        $anyPending = false;

        foreach ($byGuest as $rows) {
            $rows = collect($rows);

            if ($rows->contains(fn ($r) => self::isTransmitted($r['status'], $r['delivery_status']))) {
                continue;
            }

            $dead = fn ($r) => in_array($r['status'], [WhatsappSendLog::STATUS_FAILED, WhatsappSendLog::STATUS_CANCELLED], true);

            if ($rows->every($dead)) {
                $anyFailed = true;
            } else {
                $anyPending = true;
            }
        }

        return match (true) {
            $anyFailed => self::FAILED,
            $anyPending => self::PENDING,
            default => self::SENT,
        };
    }

    /**
     * Agrégation de simples statuts de ligne, sans voyageur (compatibilité) :
     * chaque statut est traité comme le seul envoi d'un voyageur distinct.
     *
     * @param  iterable<int, string>  $statuses  valeurs de whatsapp_send_log.status
     */
    public static function aggregate(iterable $statuses): string
    {
        return self::aggregateLogs(
            collect($statuses)->values()->map(fn ($s, $i) => ['id' => $i, 'status' => $s])
        );
    }

    private function relayActiveFor(CheckIn $checkIn): bool
    {
        if (! $this->outbox->enabled()) {
            return false;
        }

        $org = $checkIn->hotel?->organization;

        if (! $org instanceof Organization) {
            return true;
        }

        return $this->relayByOrg[$org->id] ??= PlanEntitlements::allows($org, 'whatsapp_relay');
    }
}
