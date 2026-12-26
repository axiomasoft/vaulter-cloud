<?php

declare(strict_types=1);

namespace Vaulter\Cloud\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Override;
use Vaulter\Cloud\Configuration\CloudOptions;
use Vaulter\Cloud\Support\CloudClock;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\SchemaHelpers;

final class PruneCloudSyncState extends Command
{
    #[Override]
    protected $signature = 'vaulter-cloud:prune
        {--oauth-seconds= : Retention window in seconds for expired/consumed OAuth requests}
        {--merge-seconds= : Retention window in seconds for expired/committed merge plans}
        {--command-days= : Retention window in days for historical sync commands and checkpoints}
        {--grant-days= : Retention window in days for revoked or expired offline grants}';

    #[Override]
    protected $description = 'Prune expired OAuth PKCE requests, merge plans, historical sync receipts, and stale offline grants';

    public function handle(VaulterDatabase $database, SchemaHelpers $schema, CloudOptions $options): int
    {
        $oauthSeconds = $this->intOption('oauth-seconds', $options->oauthRetentionSeconds);
        $mergeSeconds = $this->intOption('merge-seconds', $options->mergePlanRetentionSeconds);
        $commandDays = $this->intOption('command-days', $options->commandRetentionDays);
        $grantDays = $this->intOption('grant-days', $options->offlineGrantRetentionDays);

        $now = CloudClock::now();
        $nowDb = CloudClock::formatDb($now);
        $oauthCutoff = CloudClock::formatDb($now->subSeconds($oauthSeconds));
        $mergeCutoff = CloudClock::formatDb($now->subSeconds($mergeSeconds));
        $commandCutoff = CloudClock::formatDb($now->subDays($commandDays));
        $grantCutoff = CloudClock::formatDb($now->subDays($grantDays));

        /** @var array{oauth: int, merge_expired: int, merge_deleted: int, commands: int, checkpoints: int, grants: int} $counts */
        $counts = $database->transaction(static function (Connection $db) use (
            $schema,
            $nowDb,
            $oauthCutoff,
            $mergeCutoff,
            $commandCutoff,
            $grantCutoff,
        ): array {
            $oauthDeleted = $db->table($schema->table('cloud_oauth_requests'))
                ->where('expires_at', '<=', $oauthCutoff)
                ->orWhere(static function (Builder $query) use ($oauthCutoff): void {
                    $query->whereNotNull('consumed_at')->where('consumed_at', '<=', $oauthCutoff);
                })
                ->delete();

            $mergeMarkedExpired = $db->table($schema->table('cloud_merge_plans'))
                ->where('state', 'previewed')
                ->where('expires_at', '<=', $nowDb)
                ->update(['state' => 'expired']);

            $mergeDeleted = $db->table($schema->table('cloud_merge_plans'))
                ->whereIn('state', ['expired', 'committed'])
                ->where('expires_at', '<=', $mergeCutoff)
                ->delete();

            $commandsDeleted = $db->table($schema->table('cloud_sync_commands'))
                ->where('created_at', '<=', $commandCutoff)
                ->delete();

            $checkpointsDeleted = $db->table($schema->table('cloud_receipt_checkpoints'))
                ->where('recorded_at', '<=', $commandCutoff)
                ->delete();

            $grantsDeleted = $db->table($schema->table('cloud_offline_grants'))
                ->where('expires_at', '<=', $grantCutoff)
                ->orWhere(static function (Builder $query) use ($grantCutoff): void {
                    $query->whereNotNull('revoked_at')->where('revoked_at', '<=', $grantCutoff);
                })
                ->delete();

            return [
                'oauth' => $oauthDeleted,
                'merge_expired' => $mergeMarkedExpired,
                'merge_deleted' => $mergeDeleted,
                'commands' => $commandsDeleted,
                'checkpoints' => $checkpointsDeleted,
                'grants' => $grantsDeleted,
            ];
        });

        $this->info(sprintf(
            'Pruned cloud sync state: oauth=%d merge_expired=%d merge_deleted=%d commands=%d checkpoints=%d grants=%d',
            $counts['oauth'],
            $counts['merge_expired'],
            $counts['merge_deleted'],
            $counts['commands'],
            $counts['checkpoints'],
            $counts['grants'],
        ));

        return self::SUCCESS;
    }

    private function intOption(string $name, int $default): int
    {
        $raw = $this->option($name);
        if (is_numeric($raw) && (int) $raw >= 0) {
            return (int) $raw;
        }

        return $default;
    }
}
