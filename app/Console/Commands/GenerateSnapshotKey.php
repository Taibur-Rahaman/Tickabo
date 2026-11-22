<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Prints a fresh Ed25519 keypair for signing offline snapshots. Put the secret in .env, never in code. */
final class GenerateSnapshotKey extends Command
{
    protected $signature = 'tickabo:snapshot-key';

    protected $description = 'Generate an Ed25519 keypair for OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY';

    public function handle(): int
    {
        $kp = sodium_crypto_sign_keypair();
        $this->line('Add to .env (keep secret):');
        $this->line('OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY='.base64_encode(sodium_crypto_sign_secretkey($kp)));
        $this->line('Public key (scanners use this to verify snapshots): '.base64_encode(sodium_crypto_sign_publickey($kp)));

        return self::SUCCESS;
    }
}
