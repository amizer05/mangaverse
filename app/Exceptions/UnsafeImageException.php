<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a remote image is refused by SafeImageDownloader.
 * The message is safe to show to the (admin) user.
 */
class UnsafeImageException extends RuntimeException
{
}
