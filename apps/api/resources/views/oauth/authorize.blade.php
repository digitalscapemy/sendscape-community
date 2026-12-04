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
@endphp
@extends('oauth.layout')

@section('title', 'Connect '.$clientName)

@section('content')
    <h1>Connect {{ $clientName }}</h1>
    <p class="sub"><b>{{ $clientName }}</b> wants to use your Sendscape account.</p>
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
