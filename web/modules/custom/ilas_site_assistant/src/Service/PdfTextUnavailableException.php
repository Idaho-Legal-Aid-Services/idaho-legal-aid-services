<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * The text of a PDF could not be read.
 *
 * The message names the file and says what went wrong in words that are safe
 * to log and to show on the command line: it never carries a response body
 * or a server address.
 */
final class PdfTextUnavailableException extends \RuntimeException {

}
