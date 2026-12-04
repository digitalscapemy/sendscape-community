<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\BroadcastController;
use App\Mcp\Concerns\ActsForAccount;
use App\Mcp\Concerns\CallsDashboard;
use App\Mcp\Concerns\HandlesToolErrors;
use App\Mcp\Concerns\RequiresConfirmation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsDestructive]
#[IsOpenWorld]
#[Description('Send a draft broadcast to its whole audience now, or schedule it (scheduled_at + timezone). This emails real people and cannot be undone once sending starts. Two steps: call without confirm to get the audience size and a summary, show it to the user, and only call again with confirm=true if they agree.')]
class SendBroadcastTool extends Tool
{
    use ActsForAccount, CallsDashboard, HandlesToolErrors, RequiresConfirmation;

    protected string $name = 'send_broadcast';

    protected string $ability = 'broadcasts.write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'broadcast_id' => $schema->integer()->required(),
            'scheduled_at' => $schema->string()->description('Optional local time YYYY-MM-DDTHH:MM to schedule instead of sending now.'),
            'timezone' => $schema->string()->description('IANA timezone for scheduled_at, e.g. Europe/London. Required with scheduled_at.'),
            'confirm' => $schema->boolean()->description('Leave out first to get a preview; pass true only after the user agreed.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        return $this->runGuarded(function () use ($request) {
            $broadcast = $this->context()->account->broadcasts()->findOrFail((int) $request->get('broadcast_id'));
            $input = array_intersect_key($request->all(), array_flip(['scheduled_at', 'timezone']));

            if (! $this->confirmed($request)) {
                $audience = $broadcast->canBeTested() ? $broadcast->audienceQuery()->count() : 0;
                $when = isset($input['scheduled_at']) ? "at {$input['scheduled_at']} ({$input['timezone']})" : 'now';

                return $this->needsConfirmation(
                    "Send \"{$broadcast->subject}\" from {$broadcast->from_address} to {$audience} subscribed contact(s) {$when}.",
                    [
                        'broadcast_id' => $broadcast->id,
                        'status' => $broadcast->status,
                        'subject' => $broadcast->subject,
                        'from' => trim(($broadcast->from_name ? "{$broadcast->from_name} " : '')."<{$broadcast->from_address}>"),
                        'audience_type' => $broadcast->audience_type,
                        'recipients' => $audience,
                        'when' => $when,
                    ],
                );
            }

            $body = $this->dashboard(BroadcastController::class, 'send', $input, ['broadcast' => $broadcast]);
            $sent = $body['data'];
            unset($sent['html']);

            return Response::structured($sent);
        });
    }
}
