<?php

namespace App\Console\Commands;

use App\Models\CheckIn;
use App\Models\WhatsappSendLog;
use App\Services\PartnerApi\FicheDeliveryStatus;
use App\Services\Whatsapp\WhatsappOutboxService;
use App\Services\Whatsapp\WhatsappSendingGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Diagnostic du delivery_status d'une ou plusieurs fiches (API partenaire),
 * et relance ciblée de leurs envois en échec.
 *
 * Pour chaque fiche : chaque envoi du journal (voyageur × destinataire), son
 * statut, l'accusé du canal, le nombre de tentatives, l'erreur, les dates ;
 * le delivery_status selon l'ancienne règle (≤ 1.2.0) et selon la règle
 * actuelle (1.2.1), l'authority_status, et la cause lue dans le journal.
 *
 * LECTURE SEULE PAR DÉFAUT. `--resend` liste ce qui serait relancé ;
 * `--resend --apply` remet réellement en file, par le même chemin que le
 * bouton « Renvoyer » de l'admin (WhatsappOutboxService::resend : garde-fou
 * de bascule, contrôle d'identité, fiche régénérée). Ne relance JAMAIS un
 * voyageur déjà transmis (pas de doublon au poste), ni une annulation sans
 * `--include-cancelled`.
 *
 *   php artisan partner:fiche-delivery 01a2…797 01a2…a26c
 *   php artisan partner:fiche-delivery 01a2…797 --resend            # aperçu
 *   php artisan partner:fiche-delivery 01a2…797 --resend --apply    # écrit
 */
class DiagnoseFicheDelivery extends Command
{
    protected $signature = 'partner:fiche-delivery
        {fiches* : Identifiants de fiches (check_in_id)}
        {--resend : Relancer les envois en échec des voyageurs non transmis (aperçu sans --apply)}
        {--include-cancelled : Relancer aussi les envois annulés (bloqués avant envoi, arriéré, annulation admin)}
        {--apply : Écrit réellement la relance}';

    protected $description = 'Explique le delivery_status de fiches partenaires et relance leurs envois en échec.';

    public function handle(FicheDeliveryStatus $deliveryStatus, WhatsappOutboxService $outbox): int
    {
        $ids = collect($this->argument('fiches'))->map(fn ($id) => trim((string) $id))->filter()->unique()->values();
        $toResend = collect();

        foreach ($ids as $id) {
            $checkIn = CheckIn::with('guests')->find($id);

            $this->newLine();
            $this->line(str_repeat('=', 100));

            if (! $checkIn) {
                $this->error("Fiche {$id} : introuvable.");

                continue;
            }

            $logs = WhatsappSendLog::query()
                ->where('check_in_id', $checkIn->id)
                ->where('is_test', false)
                ->orderBy('created_at')
                ->get();

            $this->info("Fiche {$checkIn->id}");
            $this->line(sprintf(
                'séjour=%s  créée=%s  validée=%s  voyageurs=%d  test_mode=%s  envois journalisés=%d',
                $checkIn->status,
                $checkIn->created_at?->toDateTimeString() ?? '—',
                $checkIn->completed_at?->toDateTimeString() ?? '—',
                $checkIn->guests->count(),
                ($checkIn->metadata['test_mode'] ?? false) ? 'oui' : 'non',
                $logs->count(),
            ));

            $guestIds = $checkIn->guests->pluck('id')->all();

            $this->table(
                ['voyageur', 'dest.', 'canal', 'status', 'accusé', 'tent.', 'code', 'erreur', 'enfilé', 'envoyé', 'livré', 'màj'],
                $logs->map(fn (WhatsappSendLog $l) => [
                    Str::limit((string) $l->guest_id, 8, '').(in_array($l->guest_id, $guestIds, true) ? '' : ' (retiré)'),
                    '…'.substr(preg_replace('/\D/', '', (string) $l->recipient), -4),
                    $l->channel ?? '—',
                    $l->status,
                    $l->delivery_status ?? '—',
                    $l->attempts,
                    $l->error_code ?? '—',
                    Str::limit((string) $l->last_error, 70),
                    $this->ts($l->queued_at),
                    $this->ts($l->sent_at),
                    $this->ts($l->delivered_at),
                    $this->ts($l->updated_at),
                ])->all(),
            );

            $this->line('delivery_status ancienne règle (1.2.0) : '.$this->legacyStatus($logs, $checkIn, $deliveryStatus));
            $this->line('delivery_status actuel (1.2.1)          : '.$deliveryStatus->forCheckIn($checkIn));
            $this->line('authority_status actuel                 : '.$deliveryStatus->authorityStatusFor($checkIn));

            foreach ($this->causes($logs) as $cause) {
                $this->line('  • '.$cause);
            }

            $toResend = $toResend->merge($this->resendable($logs));
        }

        $this->renderDayContext($ids);

        if (! $this->option('resend')) {
            return self::SUCCESS;
        }

        return $this->resend($toResend, $outbox);
    }

    /** Ce que l'API renvoyait avant 1.2.1 : un seul envoi failed/cancelled suffisait. */
    private function legacyStatus(Collection $logs, CheckIn $checkIn, FicheDeliveryStatus $deliveryStatus): string
    {
        if ($logs->isEmpty()) {
            return $deliveryStatus->forCheckIn($checkIn);
        }

        $statuses = $logs->pluck('status');

        if ($statuses->contains(fn ($s) => in_array($s, [WhatsappSendLog::STATUS_FAILED, WhatsappSendLog::STATUS_CANCELLED], true))) {
            return FicheDeliveryStatus::FAILED;
        }

        return $statuses->every(fn ($s) => $s === WhatsappSendLog::STATUS_SENT) ? FicheDeliveryStatus::SENT : FicheDeliveryStatus::PENDING;
    }

    /** @return array<int, string> */
    private function causes(Collection $logs): array
    {
        if ($logs->isEmpty()) {
            return ['Aucun envoi journalisé (module inactif, relais coupé par le pack, ou enfilage non fait).'];
        }

        $causes = [];

        foreach ($logs->groupBy(fn ($l) => $l->guest_id ?? $l->id) as $guestId => $rows) {
            $transmitted = $rows->filter(fn ($l) => FicheDeliveryStatus::isTransmitted($l->status, $l->delivery_status));
            $dead = $rows->filter(fn ($l) => in_array($l->status, [WhatsappSendLog::STATUS_FAILED, WhatsappSendLog::STATUS_CANCELLED], true));
            $g = Str::limit((string) $guestId, 8, '');

            foreach ($dead as $l) {
                if (FicheDeliveryStatus::isTransmitted($l->status, $l->delivery_status)) {
                    $causes[] = "voyageur {$g} : envoi {$l->status} ({$this->errorOf($l)}) MAIS livraison accusée ({$l->delivery_status}) — transmis, statut d'échec résiduel.";
                } elseif ($transmitted->isNotEmpty()) {
                    $causes[] = "voyageur {$g} : envoi vers …".substr(preg_replace('/\D/', '', (string) $l->recipient), -4)
                        ." {$l->status} ({$this->errorOf($l)}), mais transmis à un autre destinataire.";
                }
            }

            if ($transmitted->isEmpty() && $dead->count() === $rows->count()) {
                $causes[] = "voyageur {$g} : AUCUN envoi transmis — ".$dead->map(fn ($l) => $l->status.' ('.$this->errorOf($l).')')->unique()->implode(' ; ');
            }

            foreach ($rows as $l) {
                if ($l->attempts > 1 || ($l->queued_at && $l->created_at && $l->queued_at->gt($l->created_at->copy()->addMinute()))) {
                    $causes[] = "voyageur {$g} : {$l->attempts} tentative(s), dernière remise en file le ".$this->ts($l->queued_at).'.';
                }
            }
        }

        return array_values(array_unique($causes)) ?: ['Aucun échec : tous les voyageurs sont transmis.'];
    }

    private function errorOf(WhatsappSendLog $l): string
    {
        return trim(($l->error_code ? '['.$l->error_code.'] ' : '').Str::limit((string) $l->last_error, 90)) ?: 'sans message';
    }

    /** Envois relançables : voyageur non transmis, envoi en échec (ou annulé sur demande). */
    private function resendable(Collection $logs): Collection
    {
        $states = $this->option('include-cancelled')
            ? [WhatsappSendLog::STATUS_FAILED, WhatsappSendLog::STATUS_CANCELLED]
            : [WhatsappSendLog::STATUS_FAILED];

        return $logs->groupBy(fn ($l) => $l->guest_id ?? $l->id)
            ->reject(fn ($rows) => $rows->contains(fn ($l) => FicheDeliveryStatus::isTransmitted($l->status, $l->delivery_status)))
            ->flatten(1)
            ->filter(fn ($l) => in_array($l->status, $states, true));
    }

    private function resend(Collection $jobs, WhatsappOutboxService $outbox): int
    {
        $this->newLine();

        if ($jobs->isEmpty()) {
            $this->info('Rien à relancer.');

            return self::SUCCESS;
        }

        if (! $outbox->enabled()) {
            $this->error('Canal de transmission non configuré : relance impossible.');

            return self::FAILURE;
        }

        $guard = app(WhatsappSendingGuard::class);
        $blocked = $guard->blockingReason();

        $this->line($jobs->count().' envoi(s) relançable(s) :');
        foreach ($jobs as $j) {
            $this->line("  {$j->id}  fiche {$j->check_in_id}  {$j->status}".($guard->isPreCutover($j) ? '  (antérieur à la bascule : sera annulé, pas envoyé)' : ''));
        }

        if ($blocked) {
            $this->warn("Le canal retient actuellement les envois ({$blocked}) : ils partiront quand il se libérera.");
        }

        if (! $this->option('apply')) {
            $this->warn('Aperçu seulement : relancer avec --apply pour remettre en file.');

            return self::SUCCESS;
        }

        foreach ($jobs as $j) {
            $outbox->resend($j);
            $j->refresh();
            $this->line("  {$j->id} → {$j->status}".($j->last_error ? ' ('.Str::limit($j->last_error, 80).')' : ''));
        }

        $this->info('Remis en file : ils partiront à la prochaine passe de whatsapp:dispatch (chaque minute).');

        return self::SUCCESS;
    }

    /**
     * Contexte du canal les jours des échecs : un échec isolé ou une panne
     * générale ? Décompte de TOUS les envois live enfilés ces jours-là.
     */
    private function renderDayContext(Collection $ids): void
    {
        $days = WhatsappSendLog::query()
            ->whereIn('check_in_id', $ids->all())
            ->whereIn('status', [WhatsappSendLog::STATUS_FAILED, WhatsappSendLog::STATUS_CANCELLED])
            ->pluck('created_at')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()->sort()->values();

        if ($days->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->line(str_repeat('=', 100));
        $this->info('Contexte du canal (tous établissements, envois live créés ces jours-là)');

        $rows = [];
        foreach ($days as $day) {
            WhatsappSendLog::query()
                ->where('is_test', false)
                ->whereDate('created_at', $day)
                ->selectRaw("status, coalesce(error_code, '—') as code, count(*) as total")
                ->groupBy('status', 'error_code')
                ->orderBy('status')
                ->get()
                ->each(function ($r) use (&$rows, $day) {
                    $rows[] = [$day, $r->status, $r->code, $r->total];
                });
        }

        $this->table(['jour', 'status', 'code', 'envois'], $rows);
    }

    private function ts($value): string
    {
        return $value ? Carbon::parse($value)->format('m-d H:i') : '—';
    }
}
