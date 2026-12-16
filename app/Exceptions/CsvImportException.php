<?php

namespace App\Exceptions;

use RuntimeException;

/** The import file is missing, unreadable or malformed; the message is safe to show the operator. */
class CsvImportException extends RuntimeException
{
}
