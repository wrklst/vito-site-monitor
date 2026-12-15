<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Monitoring;

use RuntimeException;

/**
 * Something that was asked for is not done, with the reason in words for the person who asked.
 */
class Refused extends RuntimeException {}
