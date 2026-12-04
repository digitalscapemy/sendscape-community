<?php

/*
 * The SES regions a customer can put a sending domain in. Every SES resource
 * is regional - identity + DKIM keys, tenant, configuration set, suppression
 * list, the SNS topic feedback arrives on - so a domain's region is fixed when
 * it is created (App\Support\SesRegions).
 *
 * A region is offered for NEW domains only once it is listed in
 * SES_REGIONS_ENABLED. Before adding one there: production access granted in
 * that region (a new region starts in the SES sandbox), its SNS topic created
 * and subscribed to /api/webhooks/sns with SNS_TOPIC_ARN_<REGION> set, IAM
 * covering arn:aws:ses:<region>:*, and `ses:setup-config-set --region=`.
 * Until then it shows as "Coming soon". The default region (SES_REGION) is
 * always enabled and keeps reading SNS_TOPIC_ARN.
 */

return [
    'enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('SES_REGIONS_ENABLED', ''))))),

    'regions' => [
        'ap-southeast-1' => ['label' => 'Singapore', 'flag' => 'SG', 'sns_topic_arn' => env('SNS_TOPIC_ARN_AP_SOUTHEAST_1')],
        // Newer SES regions publish Easy DKIM keys under a REGIONAL host, not
        // dkim.amazonses.com (podscape.ai sat pending for hours, 2026-11-14).
        // Check `dig TXT <token>.dkim.<region>.amazonses.com` before enabling a region.
        'ap-southeast-5' => ['label' => 'Malaysia', 'flag' => 'MY', 'sns_topic_arn' => env('SNS_TOPIC_ARN_AP_SOUTHEAST_5'), 'dkim_domain' => 'dkim.ap-southeast-5.amazonses.com'],
        'ap-northeast-1' => ['label' => 'Tokyo', 'flag' => 'JP', 'sns_topic_arn' => env('SNS_TOPIC_ARN_AP_NORTHEAST_1')],
        'us-east-1' => ['label' => 'North Virginia', 'flag' => 'US', 'sns_topic_arn' => env('SNS_TOPIC_ARN_US_EAST_1')],
        'eu-west-1' => ['label' => 'Ireland', 'flag' => 'IE', 'sns_topic_arn' => env('SNS_TOPIC_ARN_EU_WEST_1')],
        'sa-east-1' => ['label' => 'São Paulo', 'flag' => 'BR', 'sns_topic_arn' => env('SNS_TOPIC_ARN_SA_EAST_1')],
    ],
];
