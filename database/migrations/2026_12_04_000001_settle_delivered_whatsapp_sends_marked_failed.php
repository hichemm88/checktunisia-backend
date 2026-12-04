<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * API 1.2.1 — envois dont la livraison a été ACCUSÉE par le canal
 * (delivery_status delivered / read) mais restés en `failed` ou `cancelled`.
 *
 * Ces lignes sont arrivées chez le destinataire : leur statut d'échec est
 * résiduel (abandon après 24 h, ou échec de livraison signalé avant un accusé
 * de livraison arrivé ensuite). Elles faisaient afficher `delivery_status =
 * failed` (et « Fiche à refaire » chez le partenaire) à côté de
 * `authority_status = relayed`, et « Relancer tout » les aurait renvoyées en
 * double au poste.
 *
 * NON DESTRUCTIF : seul `status` passe à `sent` (sent_at renseigné s'il
 * manquait). last_error, error_code, attempts, les dates et l'accusé sont
 * conservés. L'ancien statut est sauvegardé ligne par ligne dans
 * `whatsapp_send_log_status_fix_20261204` ; down() le restaure.
 *
 * Écriture SQL directe, sans Eloquent : pas de webhook partenaire rejoué
 * (les partenaires relisent GET /v1/fiches/{id}, qui calcule déjà le bon
 * statut depuis 1.2.1, avec ou sans cette migration).
 */
return new class extends Migration
{
    private const BACKUP = 'whatsapp_send_log_status_fix_20261204';

    public function up(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            Schema::create(self::BACKUP, function (Blueprint $table) {
                $table->uuid('send_log_id')->primary();
                $table->uuid('check_in_id')->nullable()->index();
                $table->string('old_status', 20);
                $table->timestamp('old_sent_at')->nullable();
                $table->string('delivery_status', 20)->nullable();
                $table->timestamp('fixed_at');
            });
        }

        DB::transaction(function () {
            $now = now();

            $rows = DB::table('whatsapp_send_log')
                ->whereIn('status', ['failed', 'cancelled'])
                ->whereIn('delivery_status', ['delivered', 'read'])
                ->get(['id', 'check_in_id', 'status', 'sent_at', 'delivery_status', 'delivered_at', 'read_at']);

            foreach ($rows as $row) {
                DB::table(self::BACKUP)->insertOrIgnore([
                    'send_log_id' => $row->id,
                    'check_in_id' => $row->check_in_id,
                    'old_status' => $row->status,
                    'old_sent_at' => $row->sent_at,
                    'delivery_status' => $row->delivery_status,
                    'fixed_at' => $now,
                ]);

                DB::table('whatsapp_send_log')->where('id', $row->id)->update([
                    'status' => 'sent',
                    'sent_at' => $row->sent_at ?? $row->delivered_at ?? $row->read_at ?? $now,
                    'next_attempt_at' => null,
                    'claimed_at' => null,
                ]);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            return;
        }

        DB::transaction(function () {
            foreach (DB::table(self::BACKUP)->get() as $b) {
                DB::table('whatsapp_send_log')->where('id', $b->send_log_id)->update([
                    'status' => $b->old_status,
                    'sent_at' => $b->old_sent_at,
                ]);
            }
        });

        Schema::drop(self::BACKUP);
    }
};
