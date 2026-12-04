<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SesClient;
use App\Services\TenantProvisioner;
use App\Support\SesRegions;
use Aws\Exception\AwsException;
use Illuminate\Console\Command;

/**
 * Creates the SES configuration set every send will carry, points its SNS
 * event destination at our topic, and associates the set with every
 * existing tenant (SES refuses a tenant send whose configuration set is not
 * associated). Idempotent - re-run after adding users or changing the event
 * list. Paced: the SES admin APIs throttle at about one call a second.
 *
 * Deploy order: IAM + SNS topic policy first, then this command with
 * SES_CONFIGURATION_SET still empty, THEN set the env - the set only goes on
 * sends once both the set and the associations exist.
 *
 * Regional: run once per region (--region, default SES_REGION). A new region
 * needs its own SNS topic (SNS_TOPIC_ARN_<REGION>) before this can run there.
 */
class SetupSesConfigSet extends Command
{
    public const DEFAULT_NAME = 'sendscape-v1';

    protected $signature = 'ses:setup-config-set
                            {--name= : Configuration set name (default: SES_CONFIGURATION_SET, else sendscape-v1)}
                            {--region= : SES region (default: SES_REGION)}
                            {--dry-run : Print what would be done without calling SES}
                            {--force : Re-associate every tenant, even ones already stamped with this set}
                            {--pace=1100 : Milliseconds between tenant calls}';

    protected $description = 'Create the SES configuration set + SNS event destination and associate it with every tenant';

    public function handle(SesClient $ses, TenantProvisioner $provisioner): int
    {
        $region = $this->option('region') ?: SesRegions::default();
        if (! SesRegions::exists($region)) {
            $this->error("Unknown region {$region}.");

            return self::FAILURE;
        }
        $ses = $ses->forRegion($region);

        $topic = SesRegions::topicArn($region);
        $account = config('services.ses.account_id');
        if (! $topic || ! $account) {
            $this->error("The SNS topic for {$region} (SNS_TOPIC_ARN".($region === SesRegions::default() ? '' : '_'.strtoupper(str_replace('-', '_', $region))).') and AWS_ACCOUNT_ID must both be set.');

            return self::FAILURE;
        }

        $name = $this->option('name') ?: (config('services.ses.configuration_set') ?: self::DEFAULT_NAME);
        $force = (bool) $this->option('force');

        $users = $region === SesRegions::default()
            ? User::whereNotNull('ses_tenant_at')
                ->when(! $force, fn ($q) => $q->where(fn ($q) => $q->whereNull('ses_config_set')->orWhere('ses_config_set', '!=', $name)))
                ->orderBy('id')
                ->get()
            : User::whereHas('sesRegionStamps', fn ($q) => $q->where('region', $region)->whereNotNull('tenant_at')
                ->when(! $force, fn ($q) => $q->where(fn ($q) => $q->whereNull('config_set')->orWhere('config_set', '!=', $name))))
                ->orderBy('id')
                ->get();

        $this->info("Region: {$region}");
        $this->info("Configuration set: {$name}");
        $this->line('Event destination: '.SesClient::EVENT_DESTINATION." -> {$topic} [".implode(', ', SesClient::EVENT_TYPES).']');
        $this->line("Tenants to associate: {$users->count()}");

        if ($this->option('dry-run')) {
            foreach ($users as $user) {
                $this->line("  would associate {$user->sesTenantName()} (user {$user->id})");
            }
            $this->warn('Dry run - nothing called. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        $this->line('  set: '.$ses->ensureConfigurationSet($name));
        $this->line('  destination: '.$ses->ensureEventDestination($name, $topic));

        $failed = 0;
        foreach ($users as $i => $user) {
            if ($i > 0 && (int) $this->option('pace') > 0) {
                usleep((int) $this->option('pace') * 1000);
            }

            try {
                $this->associate($provisioner, $user, $name, $region);
                $this->line("  ✓ {$user->sesTenantName()}");
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("  ! {$user->sesTenantName()} (user {$user->id}): {$e->getMessage()}");
            }
        }

        $this->info(sprintf('Associated %d tenant(s), %d failed.', $users->count() - $failed, $failed));
        $this->line("Now set SES_CONFIGURATION_SET={$name} on every backend-image service and restart.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** One retry on throttling; anything else propagates to the per-user warning. */
    protected function associate(TenantProvisioner $provisioner, User $user, string $name, string $region): void
    {
        try {
            $provisioner->associateConfigSet($user, $name, $region);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'TooManyRequestsException') {
                throw $e;
            }
            sleep(2);
            $provisioner->associateConfigSet($user, $name, $region);
        }
    }
}
