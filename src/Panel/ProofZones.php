<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Places the validation record in DNS when the panel keeps the zone.
 */
interface ProofZones
{
    /** @return array{zone:string,local:bool} the zone a name belongs to and whether this server answers for it */
    public function authority(string $name): array;

    /** @throws ProofException */
    public function place(string $zone, string $host, string $type, string $value): void;

    public function remove(string $zone, string $host, string $type, string $value): void;
}
