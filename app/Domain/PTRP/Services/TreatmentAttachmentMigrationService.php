<?php

namespace App\Domain\PTRP\Services;

use App\Models\TreatmentEvent;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TreatmentAttachmentMigrationService
{
    public function __construct(
        private TreatmentPrivacyService $privacyService,
    ) {}

    /**
     * Migra anexos legados do disco público para o disco privado com verificação SHA-256,
     * idempotência, retomada segura e remoção da cópia pública somente após integridade confirmada.
     *
     * @return array{
     *   dry_run: bool,
     *   scanned_events: int,
     *   unique_paths: int,
     *   migrated: int,
     *   would_migrate: int,
     *   resumed_cleaned: int,
     *   would_cleanup_public: int,
     *   metadata_backfilled: int,
     *   skipped_already_migrated: int,
     *   missing: int,
     *   failed: int,
     *   public_orphans_detected: int,
     *   errors: list<array{event_id: string, code: string}>
     * }
     */
    public function migrate(bool $dryRun = false, int $chunkSize = 100): array
    {
        $privateDiskName = (string) config('privacy.private_attachment_disk', 'local');
        $publicDiskName = (string) config('privacy.legacy_public_disk', 'public');
        $attachmentDir = (string) config('privacy.attachment_directory', 'treatment_attachments');

        /** @var FilesystemAdapter $privateDisk */
        $privateDisk = Storage::disk($privateDiskName);
        /** @var FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk($publicDiskName);

        $summary = [
            'dry_run' => $dryRun,
            'scanned_events' => 0,
            'unique_paths' => 0,
            'migrated' => 0,
            'would_migrate' => 0,
            'resumed_cleaned' => 0,
            'would_cleanup_public' => 0,
            'metadata_backfilled' => 0,
            'skipped_already_migrated' => 0,
            'missing' => 0,
            'failed' => 0,
            'public_orphans_detected' => 0,
            'errors' => [],
        ];

        $processedPaths = [];
        $referencedPaths = [];

        TreatmentEvent::query()
            ->whereNotNull('attachment_path')
            ->where('attachment_path', '!=', '')
            ->orderBy('id')
            ->chunk($chunkSize, function ($events) use (
                &$summary,
                &$processedPaths,
                &$referencedPaths,
                $dryRun,
                $privateDisk,
                $publicDisk,
                $privateDiskName,
            ): void {
                foreach ($events as $event) {
                    $summary['scanned_events']++;
                    $path = (string) $event->attachment_path;
                    $referencedPaths[$path] = true;

                    if (isset($processedPaths[$path])) {
                        continue;
                    }
                    $processedPaths[$path] = true;
                    $summary['unique_paths']++;

                    if (! $this->privacyService->isSafeAttachmentPath($path)) {
                        $summary['failed']++;
                        $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'unsafe_path'];
                        Log::warning('treatment.attachment_migration_failed', [
                            'event_id' => $event->id,
                            'code' => 'unsafe_path',
                            'dry_run' => $dryRun,
                        ]);

                        continue;
                    }

                    $existsInPrivate = $privateDisk->exists($path);
                    $existsInPublic = $publicDisk->exists($path);

                    if ($existsInPrivate && ! $existsInPublic) {
                        $this->handleAlreadyInPrivate(
                            event: $event,
                            path: $path,
                            privateDisk: $privateDisk,
                            privateDiskName: $privateDiskName,
                            dryRun: $dryRun,
                            summary: $summary,
                        );

                        continue;
                    }

                    if (! $existsInPrivate && $existsInPublic) {
                        $this->handleLegacyPublicOnly(
                            event: $event,
                            path: $path,
                            privateDisk: $privateDisk,
                            publicDisk: $publicDisk,
                            privateDiskName: $privateDiskName,
                            dryRun: $dryRun,
                            summary: $summary,
                        );

                        continue;
                    }

                    if ($existsInPrivate && $existsInPublic) {
                        $this->handleBothDisksResume(
                            event: $event,
                            path: $path,
                            privateDisk: $privateDisk,
                            publicDisk: $publicDisk,
                            privateDiskName: $privateDiskName,
                            dryRun: $dryRun,
                            summary: $summary,
                        );

                        continue;
                    }

                    $summary['missing']++;
                    Log::warning('treatment.attachment_migration_missing', [
                        'event_id' => $event->id,
                        'dry_run' => $dryRun,
                    ]);
                }
            });

        if ($publicDisk->exists($attachmentDir)) {
            foreach ($publicDisk->allFiles($attachmentDir) as $publicFile) {
                if (! isset($referencedPaths[$publicFile])) {
                    $summary['public_orphans_detected']++;
                }
            }
        }

        Log::info('treatment.attachments_migration_finished', [
            'dry_run' => $summary['dry_run'],
            'scanned_events' => $summary['scanned_events'],
            'unique_paths' => $summary['unique_paths'],
            'migrated' => $summary['migrated'],
            'would_migrate' => $summary['would_migrate'],
            'resumed_cleaned' => $summary['resumed_cleaned'],
            'would_cleanup_public' => $summary['would_cleanup_public'],
            'metadata_backfilled' => $summary['metadata_backfilled'],
            'skipped_already_migrated' => $summary['skipped_already_migrated'],
            'missing' => $summary['missing'],
            'failed' => $summary['failed'],
            'public_orphans_detected' => $summary['public_orphans_detected'],
        ]);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function handleAlreadyInPrivate(
        TreatmentEvent $event,
        string $path,
        FilesystemAdapter $privateDisk,
        string $privateDiskName,
        bool $dryRun,
        array &$summary,
    ): void {
        $privateHash = $this->computeHash($privateDisk, $path);
        if ($privateHash === null) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'private_read_failed'];

            return;
        }

        $needsBackfill = TreatmentEvent::query()
            ->where('attachment_path', $path)
            ->where(function ($q) use ($privateDiskName, $privateHash): void {
                $q->whereNull('attachment_disk')
                    ->orWhere('attachment_disk', '!=', $privateDiskName)
                    ->orWhereNull('attachment_sha256')
                    ->orWhere('attachment_sha256', '!=', $privateHash);
            })
            ->exists();

        if (! $needsBackfill) {
            $summary['skipped_already_migrated']++;

            return;
        }

        if (! $dryRun) {
            DB::transaction(function () use ($path, $privateDiskName, $privateHash): void {
                TreatmentEvent::query()
                    ->where('attachment_path', $path)
                    ->update([
                        'attachment_disk' => $privateDiskName,
                        'attachment_sha256' => $privateHash,
                        'attachment_migrated_at' => DB::raw('COALESCE(attachment_migrated_at, CURRENT_TIMESTAMP)'),
                    ]);
            });
        }

        $summary['metadata_backfilled']++;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function handleLegacyPublicOnly(
        TreatmentEvent $event,
        string $path,
        FilesystemAdapter $privateDisk,
        FilesystemAdapter $publicDisk,
        string $privateDiskName,
        bool $dryRun,
        array &$summary,
    ): void {
        $sourceContents = $publicDisk->get($path);
        if ($sourceContents === null) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'public_read_failed'];

            return;
        }

        $sourceSize = strlen($sourceContents);
        $sourceHash = hash('sha256', $sourceContents);

        if ($dryRun) {
            $summary['would_migrate']++;

            return;
        }

        $written = $privateDisk->put($path, $sourceContents);
        if (! $written || ! $privateDisk->exists($path)) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'private_write_failed'];
            Log::error('treatment.attachment_migration_failed', [
                'event_id' => $event->id,
                'code' => 'private_write_failed',
            ]);

            return;
        }

        $destContents = $privateDisk->get($path);
        $destHash = $destContents !== null ? hash('sha256', $destContents) : null;
        $destSize = $destContents !== null ? strlen($destContents) : -1;

        if ($destHash !== $sourceHash || $destSize !== $sourceSize) {
            $privateDisk->delete($path);
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'integrity_mismatch'];
            Log::error('treatment.attachment_migration_failed', [
                'event_id' => $event->id,
                'code' => 'integrity_mismatch',
            ]);

            return;
        }

        DB::transaction(function () use ($path, $privateDiskName, $sourceHash): void {
            TreatmentEvent::query()
                ->where('attachment_path', $path)
                ->update([
                    'attachment_disk' => $privateDiskName,
                    'attachment_sha256' => $sourceHash,
                    'attachment_migrated_at' => now(),
                ]);
        });

        if (! $publicDisk->delete($path)) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'public_cleanup_failed'];
            Log::error('treatment.attachment_migration_failed', [
                'event_id' => $event->id,
                'code' => 'public_cleanup_failed',
            ]);

            return;
        }

        $summary['migrated']++;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function handleBothDisksResume(
        TreatmentEvent $event,
        string $path,
        FilesystemAdapter $privateDisk,
        FilesystemAdapter $publicDisk,
        string $privateDiskName,
        bool $dryRun,
        array &$summary,
    ): void {
        $privateHash = $this->computeHash($privateDisk, $path);
        $publicHash = $this->computeHash($publicDisk, $path);

        if ($privateHash === null || $publicHash === null) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'resume_read_failed'];

            return;
        }

        if ($privateHash !== $publicHash) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'hash_conflict'];
            Log::error('treatment.attachment_migration_failed', [
                'event_id' => $event->id,
                'code' => 'hash_conflict',
            ]);

            return;
        }

        if ($dryRun) {
            $summary['would_cleanup_public']++;

            return;
        }

        DB::transaction(function () use ($path, $privateDiskName, $privateHash): void {
            TreatmentEvent::query()
                ->where('attachment_path', $path)
                ->update([
                    'attachment_disk' => $privateDiskName,
                    'attachment_sha256' => $privateHash,
                    'attachment_migrated_at' => DB::raw('COALESCE(attachment_migrated_at, CURRENT_TIMESTAMP)'),
                ]);
        });

        if (! $publicDisk->delete($path)) {
            $summary['failed']++;
            $summary['errors'][] = ['event_id' => (string) $event->id, 'code' => 'public_cleanup_failed'];

            return;
        }

        $summary['resumed_cleaned']++;
    }

    private function computeHash(FilesystemAdapter $disk, string $path): ?string
    {
        $contents = $disk->get($path);
        if ($contents === null) {
            return null;
        }

        return hash('sha256', $contents);
    }
}
