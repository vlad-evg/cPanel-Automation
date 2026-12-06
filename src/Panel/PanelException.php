<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The hosting panel refused or failed a call. Each panel adapter throws its own subclass; the shared core
 * catches this one.
 */
class PanelException extends \RuntimeException
{
}
