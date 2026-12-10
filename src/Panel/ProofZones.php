<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Places the validation record in DNS when the panel keeps the zone.
 */
interface ProofZones
{
    /**
     * The zone a name belongs to and whether this server answers for it.
     *
     * A panel may add 'mirror' => true for a zone it keeps although other name servers answer for the domain
     * (a hidden primary, zones synced to a DNS service). The record is then placed there as well and still
     * shown to the customer, because the plugin cannot know whether those name servers take it from here.
     *
     * @return array{zone:string,local:bool,mirror?:bool}
     */
    public function authority(string $name): array;

    /** @throws ProofException */
    public function place(string $zone, string $host, string $type, string $value): void;

    public function remove(string $zone, string $host, string $type, string $value): void;
}
