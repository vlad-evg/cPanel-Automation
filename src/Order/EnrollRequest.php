<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\KeyService;

/**
 * What the customer chose on the configure step, checked and ready to send.
 */
final class EnrollRequest
{
    /** the plugin picks: a file on the website, or a DNS record for a wildcard name */
    public const PROOF_AUTO = 'auto';
    public const PROOF_FILE = 'http';
    public const PROOF_DNS  = 'dns';
    public const PROOFS     = [self::PROOF_AUTO, self::PROOF_FILE, self::PROOF_DNS];

    /**
     * @param string[] $extraNames
     * @param array{first_name:string,last_name:string,email:string,phone:string} $contact
     */
    private function __construct(
        public readonly string $commonName,
        public readonly array $extraNames,
        public readonly string $keyType,
        public readonly string $proof,
        public readonly array $contact,
    ) {
    }

    /**
     * @param array<string,mixed> $form the posted fields
     * @throws EnrollInputException with a message per wrong field
     */
    public static function fromForm(array $form, AccountDomains $domains): self
    {
        $text   = static fn (string $key): string => is_string($form[$key] ?? null) ? trim($form[$key]) : '';
        $errors = [];

        // the main name: one of the account's domains, optionally as a wildcard
        $domain   = strtolower($text('domain'));
        $wildcard = $text('wildcard') === '1';
        $common   = '';
        if ($domain === '' || !in_array($domain, $domains->names(), true)) {
            $errors['domain'] = 'Please choose one of your domains.';
        } else {
            $common = ($wildcard ? '*.' : '') . $domain;
        }

        // No "www." name is added here: single-name products include it on their own, and sending it as an
        // extra name makes the certificate authority refuse the whole order (seen on the sandbox, 2026-12-05).
        $extra = [];
        foreach ((array)($form['more'] ?? []) as $name) {
            $name = is_string($name) ? strtolower(trim($name)) : '';
            if ($name === '' || $name === $common) {
                continue;
            }
            if ($domains->owner($name) === null) {
                $errors['more'] = 'One of the extra names is not a domain of this account.';
                break;
            }
            $extra[] = $name;
        }
        try {
            $extra = $extra === [] ? [] : array_values(array_diff(KeyService::cleanNames($extra), [$common]));
        } catch (\InvalidArgumentException $e) {
            $errors['more'] = $e->getMessage();
        }

        $keyType = $text('key_type') !== '' ? $text('key_type') : KeyService::DEFAULT_TYPE;
        if (!in_array($keyType, KeyService::TYPES, true)) {
            $errors['key_type'] = 'Please choose a key type from the list.';
        }

        $proof = $text('proof') !== '' ? $text('proof') : self::PROOF_AUTO;
        if (!in_array($proof, self::PROOFS, true)) {
            $errors['proof'] = 'Please choose how to prove ownership.';
        } elseif ($proof === self::PROOF_FILE && $wildcard) {
            $errors['proof'] = 'A wildcard certificate can only be proven with a DNS record.';
        }

        $contact = [
            'first_name' => mb_substr($text('first_name'), 0, 60),
            'last_name'  => mb_substr($text('last_name'), 0, 60),
            'email'      => $text('email'),
            'phone'      => (string)preg_replace('/[^0-9+]/', '', $text('phone')),
        ];
        if (mb_strlen($contact['first_name']) < 2) {
            $errors['first_name'] = 'Please enter your first name.';
        }
        if (mb_strlen($contact['last_name']) < 2) {
            $errors['last_name'] = 'Please enter your last name.';
        }
        if (strlen($contact['email']) > 200 || filter_var($contact['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid e-mail address.';
        }
        if (!preg_match('/^\+?[0-9]{6,15}$/', $contact['phone'])) {
            $errors['phone'] = 'Please enter a phone number with the country code, for example +37120000000.';
        }

        if ($errors !== []) {
            throw new EnrollInputException($errors);
        }

        return new self($common, $extra, $keyType, $proof, $contact);
    }

    /** @return string[] the main name first */
    public function names(): array
    {
        return array_merge([$this->commonName], $this->extraNames);
    }

    /** @return array<string,mixed> what was chosen, kept with the certificate to fill in the form of its renewal */
    public function choices(): array
    {
        $wildcard = str_starts_with($this->commonName, '*.');

        return [
            'domain'   => $wildcard ? substr($this->commonName, 2) : $this->commonName,
            'wildcard' => $wildcard,
            'more'     => $this->extraNames,
            'key_type' => $this->keyType,
            'proof'    => $this->proof,
            'contact'  => $this->contact,
        ];
    }

    /** The method the Gateway is told for one name. */
    public function methodFor(string $name): string
    {
        if ($this->proof === self::PROOF_DNS || str_starts_with($name, '*.')) {
            return self::PROOF_DNS;
        }

        return self::PROOF_FILE;
    }

    /** @return array<string,mixed> the body of the Gateway's "complete order" call, without the CSR */
    public function toGateway(): array
    {
        $person = $this->contact + ['title' => 'Administrator'];
        $body   = [
            'common_name' => ['name' => $this->commonName, 'validation_method' => $this->methodFor($this->commonName)],
            'contacts'    => ['administrator' => $person, 'technical' => $person],
        ];
        if ($this->extraNames !== []) {
            $body['alternative_names'] = array_map(fn (string $n): array => ['name' => $n, 'validation_method' => $this->methodFor($n)], $this->extraNames);
        }

        return $body;
    }
}
