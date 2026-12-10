<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class SystemDefaultSeeder extends Seeder
{
    public function run()
    {
        // ── ML Configurations ──────────────────────────────────────
        if (setting('ML.faceModelPack') === null) {
            setting()->set('ML.faceModelPack', 'buffalo_l');
        }
        if (setting('ML.faceDetThresh') === null) {
            setting()->set('ML.faceDetThresh', 0.5);
        }
        if (setting('ML.clipModelName') === null || setting('ML.clipModelName') === 'openai/clip-vit-base-patch32') {
            setting()->set('ML.clipModelName', 'google/siglip-base-patch16-224');
        }
        if (setting('ML.siglipModelName') === null) {
            setting()->set('ML.siglipModelName', 'google/siglip-base-patch16-224');
        }
        if (setting('ML.florenceModelName') === null) {
            setting()->set('ML.florenceModelName', 'microsoft/Florence-2-base');
        }
        if (setting('ML.whisperModelName') === null) {
            setting()->set('ML.whisperModelName', 'large-v3-turbo');
        }
        if (setting('ML.objectDetThresh') === null) {
            setting()->set('ML.objectDetThresh', 0.5);
        }
        if (setting('ML.hdbscanMinCluster') === null) {
            setting()->set('ML.hdbscanMinCluster', 2);
        }
        if (setting('ML.hdbscanMinSamples') === null) {
            setting()->set('ML.hdbscanMinSamples', 1);
        }
        if (setting('ML.apiKey') === null) {
            $envMlKey = (string) (env('ML_API_KEY') ?: getenv('ML_API_KEY') ?: '');
            if ($envMlKey !== '') {
                setting()->set('ML.apiKey', $envMlKey);
            }
        }

        // ── Cron Task Schedules ────────────────────────────────────
        if (setting('Cron.trashPurge') === null) {
            setting()->set('Cron.trashPurge', '0 2 * * *');
        }
        if (setting('Cron.mlCluster') === null) {
            setting()->set('Cron.mlCluster', '0 * * * *');
        }
        if (setting('Cron.mlSweep') === null) {
            setting()->set('Cron.mlSweep', '*/5 * * * *');
        }
        if (setting('Cron.cleanTemp') === null) {
            setting()->set('Cron.cleanTemp', '30 1 * * *');
        }

        // ── Email / SMTP Settings (loaded from env only; never hardcoded) ──
        if (setting('Email.protocol') === null) {
            setting()->set('Email.protocol', 'smtp');
        }
        $smtpHost = (string) (env('SMTP_HOST') ?: getenv('SMTP_HOST') ?: '');
        $smtpUser = (string) (env('SMTP_USER') ?: getenv('SMTP_USER') ?: '');
        $smtpPass = (string) (env('SMTP_PASS') ?: getenv('SMTP_PASS') ?: '');
        $fromEmail = (string) (env('MAIL_FROM_EMAIL') ?: getenv('MAIL_FROM_EMAIL') ?: '');
        $fromName  = (string) (env('MAIL_FROM_NAME') ?: getenv('MAIL_FROM_NAME') ?: 'Chege Photos System');

        if (setting('Email.SMTPHost') === null && $smtpHost !== '') {
            setting()->set('Email.SMTPHost', $smtpHost);
        }
        if (setting('Email.SMTPUser') === null && $smtpUser !== '') {
            setting()->set('Email.SMTPUser', $smtpUser);
        }
        if (setting('Email.SMTPPass') === null && $smtpPass !== '') {
            setting()->set('Email.SMTPPass', $smtpPass);
        }
        if (setting('Email.SMTPPort') === null) {
            setting()->set('Email.SMTPPort', (int) (env('SMTP_PORT') ?: getenv('SMTP_PORT') ?: 465));
        }
        if (setting('Email.SMTPCrypto') === null) {
            setting()->set('Email.SMTPCrypto', (string) (env('SMTP_CRYPTO') ?: getenv('SMTP_CRYPTO') ?: 'ssl'));
        }
        if (setting('Email.fromEmail') === null && $fromEmail !== '') {
            setting()->set('Email.fromEmail', $fromEmail);
        }
        if (setting('Email.fromName') === null) {
            setting()->set('Email.fromName', $fromName);
        }

        echo "System default settings (ML, Crons, SMTP) successfully seeded!\n";

        // ── Seed Admin & SuperAdmin Accounts ───────────────────────
        echo "Seeding Admin and SuperAdmin accounts...\n";
        $this->call(AdminSeeder::class);
        $this->call(SuperAdminSeeder::class);
    }
}
