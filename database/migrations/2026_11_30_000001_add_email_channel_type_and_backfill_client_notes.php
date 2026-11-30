<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE client_channels DROP CONSTRAINT IF EXISTS client_channels_type_check');
            DB::statement("ALTER TABLE client_channels ADD CONSTRAINT client_channels_type_check CHECK (type IN ('api','ftp','webhook','email'))");
        }

        $clients = DB::table('clients')
            ->select('id', 'notes')
            ->whereNotNull('notes')
            ->orderBy('id')
            ->get();

        foreach ($clients as $client) {
            $notes = is_string($client->notes) ? json_decode($client->notes, true) : $client->notes;
            $emailCfg = is_array($notes) ? ($notes['channels']['email'] ?? null) : null;
            if (! is_array($emailCfg)) {
                continue;
            }

            $exists = DB::table('client_channels')
                ->where('client_id', $client->id)
                ->where('type', 'email')
                ->exists();

            if ($exists) {
                continue;
            }

            $isOn = ! empty($emailCfg['on']);

            DB::table('client_channels')->insert([
                'client_id' => $client->id,
                'type' => 'email',
                'config' => json_encode([
                    'list' => array_values((array) ($emailCfg['list'] ?? [])),
                    'alerts' => is_array($emailCfg['alerts'] ?? null) ? $emailCfg['alerts'] : [],
                    'health' => $emailCfg['health'] ?? ($isOn ? 'ok' : 'off'),
                ]),
                'status' => $isOn ? 'active' : 'disabled',
                'failure_count' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::table('client_channels')->where('type', 'email')->delete();
            DB::statement('ALTER TABLE client_channels DROP CONSTRAINT IF EXISTS client_channels_type_check');
            DB::statement("ALTER TABLE client_channels ADD CONSTRAINT client_channels_type_check CHECK (type IN ('api','ftp','webhook'))");
        }
    }
};
