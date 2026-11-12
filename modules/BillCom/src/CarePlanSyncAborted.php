<?php

namespace Modules\BillCom;

use RuntimeException;

/**
 * The care-plan sync stopped before writing anything because Bill.com's
 * answer looked incomplete (empty listings, or a mass switch-off).
 */
class CarePlanSyncAborted extends RuntimeException {}
