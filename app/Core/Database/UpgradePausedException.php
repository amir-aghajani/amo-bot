<?php

declare(strict_types=1);

namespace App\Core\Database;

/** Thrown through an upgrade between two of its batches to end its run there; Upgrades::run() alone throws and catches it. */
final class UpgradePausedException extends \RuntimeException {}
