<?php
/**
 * Constants PHPStan cannot see, because they are define()d at runtime in the
 * plugin bootstrap rather than declared with const.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC;

define(__NAMESPACE__ . '\\PLUGIN_DIR', __DIR__);
define(__NAMESPACE__ . '\\VERSION', '0.0.0');
