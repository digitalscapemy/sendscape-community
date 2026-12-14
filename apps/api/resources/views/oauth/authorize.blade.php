@php
    /**
     * MCP OAuth consent screen, rendered by Passport's /oauth/authorize.
     * Variables from Passport: $client, $user, $scopes, $request, $authToken.
     * The account picked here is the one every tool acts on (mcp_connections,
     * read by ResolveMcpAccount). Connect posts to OUR route, which records
     * the pick and then hands over to Passport's approve controller.
     */
    $clientName = $client->name ?? 'An application';
    $accounts = \App\Http\Controllers\McpOAuthController::accountsFor($user);
    // Every client here came through open Dynamic Client Registration (no
    // owner): its name is self-asserted, so it is labelled unverified and the
    // real destination of the code is shown next to it (phishing guard).
    $unverified = empty($client->owner_id);
    $target = \App\Http\Controllers\McpOAuthController::redirectTarget($request, $client);
@endphp
@extends('oauth.layout')

@section('title', 'Connect '.$clientName)

@section('content')
    <h1>Connect {{ $clientName }}</h1>
    <p class="sub"><b>{{ $clientName }}</b> wants to use your Sendscape account.</p>

    <div class="notice">
        @if ($unverified)
            <span class="badge">Unverified app</span>
            <p>Sendscape has not verified this app. Its name was supplied by the app itself.</p>
        @endif
        <p>After you connect, you will be sent to:</p>
        <p class="target">{{ $target['display'] }}</p>
        @if ($target['local'])
            <p>This is an app on this device.</p>
        @endif
        <p>Only connect if you started this from an app you trust and the address above belongs to it.</p>
    </div>
    <p class="who">Signed in as <b>{{ $user->name }}</b> ({{ $user->email }})</p>

    @if ($errors->any())
        <div class="error">{{ $errors->first() }}</div>
    @endif

    <form id="approve" method="post" action="{{ route('mcp.oauth.approve') }}">
        @csrf
        <input type="hidden" name="auth_token" value="{{ $authToken }}">

        <p class="label">Account</p>
        <ul class="accounts">
            @foreach ($accounts as $i => $account)
                <li>
                    <label>
                        <input type="radio" name="account" value="{{ $account['id'] }}" @checked($i === 0)>
                        <span>
                            {{ $account['name'] }}
                            <small>{{ ucfirst($account['role']) }}</small>
                        </span>
                    </label>
                </li>
            @endforeach
        </ul>
    </form>

    <p class="label">It will be able to</p>
    <ul class="scopes">
        @foreach ([
            'Send email and read delivery logs and stats',
            'Manage domains, contacts, broadcasts, suppressions and webhooks',
            'Only do what your role on the chosen account allows',
        ] as $line)
            <li>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                <span>{{ $line }}.</span>
            </li>
        @endforeach
    </ul>

    <div class="actions">
        <form method="post" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit" class="btn-ghost">Cancel</button>
        </form>
        <div style="flex:1">
            <button type="submit" form="approve" class="btn-primary">Connect</button>
        </div>
    </div>

    <p class="foot">Broadcasts and deletions always ask you to confirm first. Disconnect any time in the dashboard under AI assistants.</p>
@endsection
