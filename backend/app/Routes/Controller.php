<?php
declare(strict_types=1);

namespace JH\Routes;

/**
 * Legacy entry-point class retained for backwards compatibility.
 * All routes now live in domain controllers under JH\Routes\Controllers\*Controller.php,
 * which are auto-discovered by JH\Routes\Load.
 */
class Controller extends BaseController
{
}
