<?php

namespace Modules\ClientReports\Services;

use RuntimeException;

/**
 * The report stopped being sendable while a send waited for its turn: a
 * recompile replaced it with a newer copy. Nothing was emailed.
 */
class ReportNotSendableException extends RuntimeException {}
