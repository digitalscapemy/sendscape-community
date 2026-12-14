<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\BroadcastController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\ToolException;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Description('Send a test copy of a draft or scheduled broadcast to up to 3 addresses (defaults to you), rendered with a real contact merge values. Does not touch the audience. Limited to 6 per minute and 30 per hour.')]
class SendTestBroadcastTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors;

    protected string $name = 'send_test_broadcast';

    protected string $ability = 'broadcasts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'broadcast_id' => $schema->integer()->required(),
            'to' => $schema->array()->items($schema->string())->max(3)->description('Up to 3 addresses. Default: your own email.'),
            'contact_id' => $schema->integer()->description('Render merge tags with this contact (default: the first in the audience).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $context = $this->context();
            $broadcast = $context->account->broadcasts()->findOrFail((int) $request->get('broadcast_id'));

            // The dashboard route's throttle:broadcast-test, in the SAME
            // buckets: its own limits, keyed the way ThrottleRequests keys a
            // named limiter (md5(name.key)), for the same person - so MCP and
            // the dashboard together never get more than one cap.
            $limits = [];
            foreach (self::dashboardLimits($context->actor) as $limit) {
                $limits[md5(self::LIMITER.$limit->key)] = [$limit->maxAttempts, $limit->decaySeconds];
            }
            foreach ($limits as $key => [$max, $decay]) {
                if (RateLimiter::tooManyAttempts($key, $max)) {
                    throw new ToolException('Too many test sends - try again in '.RateLimiter::availableIn($key).' seconds.');
                }
            }
            foreach ($limits as $key => [$max, $decay]) {
                RateLimiter::hit($key, $decay);
            }

            $input = array_intersect_key($request->all(), array_flip(['to', 'contact_id']));
            $body = $this->dashboard(BroadcastController::class, 'test', $input, ['broadcast' => $broadcast]);

            return Response::structured($body['data']);
        });
    }

    /** The named limiter on POST /broadcasts/{id}/test (AppServiceProvider). */
    public const LIMITER = 'broadcast-test';

    /**
     * The dashboard limiter's limits for this person, read from the limiter
     * itself so a change to its numbers or keys reaches MCP too.
     *
     * @return list<Limit>
     */
    public static function dashboardLimits(User $actor): array
    {
        $resolve = RateLimiter::limiter(self::LIMITER);
        if ($resolve === null) {
            return [
                Limit::perMinute(6)->by('broadcast-test-min:'.$actor->id),
                Limit::perHour(30)->by('broadcast-test-hour:'.$actor->id),
            ];
        }

        $request = HttpRequest::create('/', 'POST');
        $request->setUserResolver(fn () => $actor);

        return array_values(array_filter(Arr::wrap($resolve($request)), fn ($l) => $l instanceof Limit));
    }
}
