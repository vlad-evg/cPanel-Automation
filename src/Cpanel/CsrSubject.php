<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The organisation fields of a certificate request. cPanel refuses to build a CSR without country, state,
 * city and organisation. For domain-validated certificates the CA ignores them; for OV / EV they must be real.
 */
final class CsrSubject
{
    public readonly string $country;
    public readonly string $state;
    public readonly string $city;
    public readonly string $organization;
    public readonly string $unit;
    public readonly string $email;

    public function __construct(string $country, string $state, string $city, string $organization, string $unit = '', string $email = '')
    {
        $country = strtoupper(trim($country));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            throw new \InvalidArgumentException('Please choose a country.');
        }
        $this->country      = $country;
        $this->state        = self::text($state, 'state or province');
        $this->city         = self::text($city, 'city');
        $this->organization = self::text($organization, 'organisation');
        $this->unit         = $unit === '' ? '' : self::text($unit, 'department');
        $email              = trim($email);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('The e-mail address is not valid.');
        }
        $this->email = $email;
    }

    /** @return array<string,string> the arguments of SSL::generate_csr */
    public function toUapi(): array
    {
        return array_filter([
            'countryName'            => $this->country,
            'stateOrProvinceName'    => $this->state,
            'localityName'           => $this->city,
            'organizationName'       => $this->organization,
            'organizationalUnitName' => $this->unit,
            'emailAddress'           => $this->email,
        ], static fn (string $v): bool => $v !== '');
    }

    private static function text(string $value, string $what): string
    {
        // control characters out, runs of spaces to one; X.509 limits these fields to 64 (state: 128) characters
        $value = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value)));
        if (mb_strlen($value) < 2) {
            throw new \InvalidArgumentException('Please enter the ' . $what . '.');
        }

        return mb_substr($value, 0, 64);
    }
}
