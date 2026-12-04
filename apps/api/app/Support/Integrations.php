<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Integrations the superadmin Integrations page shows beyond core's own
 * (Google, GitHub, S3, R2, automations, Anthropic). An edition package
 * registers its extras here - Cloud adds billing providers, the affiliate
 * program and ad pixels - so core never names them.
 *
 * Bound as a container singleton (AppServiceProvider).
 */
final class Integrations
{
    /** @var array<string, array{status: \Closure(): array, update: \Closure(Request): void}> */
    protected array $extra = [];

    /**
     * @param  \Closure(): array  $status  The integration's status block.
     * @param  \Closure(Request): void  $update  Validates and stores a PATCH; throws ValidationException.
     */
    public function register(string $key, \Closure $status, \Closure $update): void
    {
        $this->extra[$key] = ['status' => $status, 'update' => $update];
    }

    public function has(string $key): bool
    {
        return isset($this->extra[$key]);
    }

    /** @return array<string, array> */
    public function statuses(): array
    {
        return array_map(fn (array $i) => ($i['status'])(), $this->extra);
    }

    public function update(string $key, Request $request): void
    {
        ($this->extra[$key]['update'])($request);
    }
}
