<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Preferences;

use Magento\Framework\Exception\LocalizedException;

/** Only messages authored for preference users may be returned in JSON. */
class PreferenceException extends LocalizedException
{
}
