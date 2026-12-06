<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * Places the validation file on a website, as the owner of that website.
 */
interface ProofFiles
{
    /**
     * @return string where the file was put, to remove it later
     * @throws ProofException
     */
    public function place(string $websiteFolder, string $fileName, string $content): string;

    public function remove(string $path): void;
}
