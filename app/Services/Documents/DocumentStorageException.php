<?php

namespace App\Services\Documents;

use RuntimeException;

/**
 * The document file could not be written. Rendered as a generic 503; the
 * reason (which may contain paths) stays in the log.
 */
class DocumentStorageException extends RuntimeException {}
