<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

use RuntimeException;

/**
 * A staged attachment can't be stored or used; the message is safe to show to the caller.
 */
final class AttachmentException extends RuntimeException
{
}
