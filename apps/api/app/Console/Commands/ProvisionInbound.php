<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Services\S3Config;
use App\Services\SesClient;
use App\Support\Brand;
use Illuminate\Console\Command;

/**
 * One-time (idempotent) AWS setup for receiving: the receipt rule set with a
 * catch-all rule that stores raw mail in the inbound bucket and notifies the
 * inbound SNS topic, activated in the inbound region.
 *
 * The bucket and the topic are NOT created here - they need policies that
 * name this account, and getting those wrong silently drops mail. The
 * command prints both policies to paste in, then checks the config.
 */
class ProvisionInbound extends Command
{
    protected $signature = 'inbound:provision {--dry-run : Print what would change without calling AWS}';

    protected $description = 'Set up SES receiving (receipt rule set + catch-all rule) in the inbound region';

    public function handle(SesClient $ses, S3Config $s3): int
    {
        $region = Domain::inboundRegion();
        $bucket = (string) $s3->bucket();
        $prefix = (string) config('services.ses.inbound.prefix', 'raw/');
        $ruleSet = (string) config('services.ses.inbound.rule_set', 'sendscape-inbound');
        $topic = (string) $s3->topicArn();
        $account = (string) config('services.ses.account_id');

        if ($bucket === '' || $topic === '' || $account === '') {
            $this->error('Set the bucket and SNS topic (superadmin > Integrations > Amazon S3, or SES_INBOUND_BUCKET / SNS_INBOUND_TOPIC_ARN) and AWS_ACCOUNT_ID first.');

            return self::FAILURE;
        }

        $this->line("Inbound region: {$region}  (MX host: ".Domain::inboundMxHost().')');
        $this->line("Bucket:         s3://{$bucket}/{$prefix}");
        $this->line("Topic:          {$topic}");
        $this->newLine();

        $this->line('Bucket policy (S3 > bucket > Permissions) - lets SES write mail into the bucket:');
        $this->line(json_encode([
            'Version' => '2012-10-17',
            'Statement' => [[
                'Sid' => 'AllowSESPuts',
                'Effect' => 'Allow',
                'Principal' => ['Service' => 'ses.amazonaws.com'],
                'Action' => 's3:PutObject',
                'Resource' => "arn:aws:s3:::{$bucket}/{$prefix}*",
                'Condition' => [
                    'StringEquals' => ['AWS:SourceAccount' => $account],
                    'StringLike' => ['AWS:SourceArn' => "arn:aws:ses:{$region}:{$account}:receipt-rule-set/{$ruleSet}:receipt-rule/*"],
                ],
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();

        $this->line('Topic access policy statement (SNS > topic > Access policy) - lets SES publish:');
        $this->line(json_encode([
            'Sid' => 'AllowSESPublishInbound',
            'Effect' => 'Allow',
            'Principal' => ['Service' => 'ses.amazonaws.com'],
            'Action' => 'sns:Publish',
            'Resource' => $topic,
            'Condition' => ['StringEquals' => ['AWS:SourceAccount' => $account]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->newLine();
        $this->line('Then subscribe '.Brand::apiUrl().'/api/webhooks/sns to the topic (HTTPS) and add a');
        $this->line("lifecycle rule expiring {$prefix} after 2 days (raw/ is only a landing zone: kept mail moves to inbound/, which logs:prune expires).");
        $this->newLine();

        try {
            $done = $ses->forRegion($region)->ensureReceiptRules($ruleSet, $bucket, $prefix, $topic, (bool) $this->option('dry-run'));
        } catch (\Throwable $e) {
            $this->error('SES refused: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($done as $step) {
            $this->line(($this->option('dry-run') ? '  would ' : '  ').$step);
        }

        $this->info($this->option('dry-run') ? 'Dry run - nothing changed.' : 'Receipt rules in place.');

        return self::SUCCESS;
    }
}
