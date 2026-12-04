<?php

namespace App\Services;

use App\Models\Setting;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;

/**
 * Configuration for one OAuth sign-in provider (Google, GitHub). Resolution is
 * per-field: superadmin-saved DB settings win, env config is the fallback, so
 * env-only deploys keep working with no DB rows at all.
 *
 * Settings live under "{key}.*" and env under services.{key}.*, so each
 * provider is a two-method subclass.
 */
abstract class SocialAuthConfig
{
    /** Settings prefix, services.php key and route segment, e.g. "google". */
    abstract public function key(): string;

    /** @return class-string<AbstractProvider> */
    abstract protected function providerClass(): string;

    public function clientId(): ?string
    {
        return Setting::get("{$this->key()}.client_id") ?: config("services.{$this->key()}.client_id");
    }

    public function clientSecret(): ?string
    {
        return Setting::get("{$this->key()}.client_secret") ?: config("services.{$this->key()}.client_secret");
    }

    /**
     * Derived from APP_URL unless explicitly overridden in DB or env.
     * Deliberately NOT the url() helper: that builds from the incoming
     * request (proxy headers, whichever host reached us), which produced
     * mangled URIs like http://sendscape.ai:443 in production. APP_URL is
     * deterministic - the same URI on every request, matching what was
     * registered with the provider.
     */
    public function redirectUri(): string
    {
        return Setting::get("{$this->key()}.redirect_uri")
            ?: config("services.{$this->key()}.redirect")
            ?: rtrim(config('app.url'), '/')."/api/auth/{$this->key()}/callback";
    }

    /**
     * Once the superadmin saves the toggle, the DB row governs. Before that
     * (row absent), presence of env credentials implies enabled, so existing
     * env-only setups are not silently turned off.
     */
    public function enabledFlag(): bool
    {
        $flag = Setting::get("{$this->key()}.enabled");

        if ($flag !== null) {
            return $flag === '1';
        }

        return (bool) (config("services.{$this->key()}.client_id") && config("services.{$this->key()}.client_secret"));
    }

    /**
     * The one gate the public config endpoint and auth controllers use -
     * "enabled but missing credentials" can never half-work.
     */
    public function available(): bool
    {
        return $this->enabledFlag() && $this->clientId() && $this->clientSecret();
    }

    /**
     * Built explicitly rather than via Socialite::driver(): the manager
     * memoizes drivers, so a late Config::set would be silently ignored.
     * buildProvider takes the config directly and mocks cleanly.
     */
    public function provider(): AbstractProvider
    {
        return Socialite::buildProvider($this->providerClass(), [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect' => $this->redirectUri(),
        ]);
    }

    /**
     * Superadmin GET payload. The secret is write-only: only has_secret is
     * ever exposed.
     */
    public function status(): array
    {
        $dbConfigured = Setting::get("{$this->key()}.client_id") || Setting::get("{$this->key()}.client_secret");
        $envConfigured = config("services.{$this->key()}.client_id") || config("services.{$this->key()}.client_secret");

        return [
            'enabled' => $this->enabledFlag(),
            'configured' => (bool) ($this->clientId() && $this->clientSecret()),
            'client_id' => $this->clientId(),
            'has_secret' => (bool) $this->clientSecret(),
            'redirect_uri' => $this->redirectUri(),
            'source' => $dbConfigured ? 'database' : ($envConfigured ? 'env' : 'unconfigured'),
        ];
    }
}
