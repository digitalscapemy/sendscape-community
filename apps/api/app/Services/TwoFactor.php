<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use OTPHP\TOTP;

/**
 * TOTP enrollment and verification.
 *
 * Deliberately NOT Laravel Fortify: its challenge flow is built on the
 * stateful web session guard, and this dashboard is stateless Sanctum bearer
 * tokens with a hand-written AuthController. The budget would have gone on
 * overriding Fortify's response contracts while inheriting a session
 * dependency the API does not have.
 */
class TwoFactor
{
    /** 30-second steps, six digits - what every authenticator app assumes. */
    public const PERIOD = 30;

    /**
     * +/- one step of clock skew. Do not widen: each extra step multiplies the
     * number of codes valid at any given instant.
     */
    public const WINDOW = 1;

    public function generateSecret(): string
    {
        return TOTP::generate()->getSecret();
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setPeriod(self::PERIOD);
        $totp->setLabel($user->email);
        $totp->setIssuer((string) config('app.name'));

        return $totp->getProvisioningUri();
    }

    /**
     * Verify a code and return the timestep it belongs to, or null.
     *
     * The timestep is the point: otphp's verify() answers yes/no, which is not
     * enough to stop a replay. Candidate steps are walked explicitly so the
     * caller can record which one was accepted and refuse anything at or
     * before it next time.
     *
     * @param  int|null  $sinceStep  Reject any step at or before this one.
     */
    public function verify(string $secret, string $code, ?int $sinceStep = null, ?int $at = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{6}$/', (string) $code)) {
            return null;
        }

        $totp = TOTP::createFromSecret($secret);
        $totp->setPeriod(self::PERIOD);

        // The application clock, not time(): everything else in this codebase
        // reads now(), and using the raw system clock here would make the
        // service untestable and quietly ignore any app-level time control.
        $now = $at ?? now()->getTimestamp();
        $current = intdiv($now, self::PERIOD);

        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            $step = $current + $offset;

            if ($sinceStep !== null && $step <= $sinceStep) {
                continue;
            }

            // hash_equals: a naive === leaks position through timing.
            if (hash_equals($totp->at($step * self::PERIOD), (string) $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Eight single-use codes.
     *
     * Stored encrypted rather than hashed, which is Fortify's model. Hashing
     * would make "show me my codes again" impossible and turn every lost-codes
     * user into a support ticket - and an attacker holding both the database
     * and APP_KEY already has the TOTP secret, which is strictly more useful
     * to them than the codes.
     *
     * @return list<string>
     */
    public function recoveryCodes(): array
    {
        return Collection::times(8, fn () => Str::random(10).'-'.Str::random(10))->all();
    }

    /**
     * The enrollment QR, as a base64 SVG data URI for an <img> tag.
     *
     * An SVG loaded through <img> is a non-scriptable context, unlike raw
     * markup handed to dangerouslySetInnerHTML. SvgImageBackEnd is pure PHP,
     * so the container needs neither GD nor Imagick.
     */
    public function qrDataUri(string $otpauthUrl): string
    {
        $writer = new Writer(new ImageRenderer(
            // Zero margin - the card supplies its own padding.
            new RendererStyle(232, 0),
            new SvgImageBackEnd
        ));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($otpauthUrl));
    }
}
