<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A domain's DKIM key pair when Sendscape signs mail itself (SMTP driver).
 *
 * @property string $driver
 * @property string $domain
 * @property string $dkim_selector
 * @property string $dkim_public_key Base64 DER (the "p=" value of the TXT record).
 * @property string $dkim_private_key PEM, encrypted at rest with APP_KEY.
 * @property ?Carbon $dkim_verified_at
 */
class TransportIdentity extends Model
{
    protected $fillable = [
        'driver',
        'domain',
        'dkim_selector',
        'dkim_public_key',
        'dkim_private_key',
        'dkim_verified_at',
    ];

    protected $hidden = ['dkim_private_key'];

    protected function casts(): array
    {
        return [
            'dkim_private_key' => 'encrypted',
            'dkim_verified_at' => 'datetime',
        ];
    }

    /** Host the DKIM TXT record lives at. */
    public function dkimHost(): string
    {
        return "{$this->dkim_selector}._domainkey.{$this->domain}";
    }

    /** The TXT value to publish at dkimHost(). */
    public function dkimRecord(): string
    {
        return 'v=DKIM1; k=rsa; p='.$this->dkim_public_key;
    }
}
