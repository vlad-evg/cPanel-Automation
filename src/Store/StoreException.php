<?php

declare(strict_types=1);

namespace SslPlugin\Store;

final class StoreException extends \RuntimeException
{
    /** the folder or file is not what it should be (wrong owner, a link, open to others) */
    public const UNSAFE = 1;
    /** the file exists but is not valid store data; it is left untouched */
    public const CORRUPT = 2;
    /** written by a newer plugin version */
    public const NEWER = 3;
    /** reading, writing or locking failed */
    public const IO = 4;
    /** another run holds the lock for too long */
    public const BUSY = 5;
}
