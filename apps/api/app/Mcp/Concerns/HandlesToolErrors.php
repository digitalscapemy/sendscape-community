<?php

namespace App\Mcp\Concerns;

use App\Exceptions\DomainRefused;
use App\Exceptions\SendRejected;
use App\Mcp\ToolException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Wraps a tool body so failures become clean, recoverable MCP errors (text the
 * model can act on, isError: true) instead of raw 500s. Unexpected throwables
 * are reported and returned with a safe message. 
 */
trait HandlesToolErrors
{
    /**
     * @param  callable():(Response|ResponseFactory)  $fn
     */
    protected function runGuarded(callable $fn): Response|ResponseFactory
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return Response::error('Validation failed: '.implode(' ', Arr::flatten($e->errors())));
        } catch (AuthorizationException $e) {
            return Response::error('Permission denied: '.($e->getMessage() ?: 'your account is not allowed to perform this action.'));
        } catch (ModelNotFoundException) {
            return Response::error('Not found: the requested record does not exist in this account.');
        } catch (SendRejected $e) {
            // The same machine code /v1 returns, so docs and the model agree.
            return Response::error("{$e->reason}: {$e->getMessage()}");
        } catch (DomainRefused $e) {
            return Response::error($e->getMessage());
        } catch (ToolException $e) {
            return Response::error($e->getMessage());
        } catch (HttpResponseException $e) {
            $body = json_decode((string) $e->getResponse()->getContent(), true);

            return Response::error((string) ($body['message'] ?? 'The request was refused.'));
        } catch (HttpExceptionInterface $e) {
            return Response::error(match ($e->getStatusCode()) {
                403, 404 => 'Not found: the requested record does not exist in this account.',
                default => $e->getMessage() ?: 'The request was refused.',
            });
        } catch (Throwable $e) {
            report($e);

            return Response::error('Unexpected error while running the tool. Try again, or use the Sendscape dashboard.');
        }
    }
}
