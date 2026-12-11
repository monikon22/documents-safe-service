<?php

namespace App\Services\Documents\Validation;

use RuntimeException;

/**
 * The upload is not an acceptable document. The message is written for the
 * uploader and is shown in the 422 response, so it must stay free of paths
 * and internals.
 */
class InvalidDocumentException extends RuntimeException {}
