<?php namespace Renick\Matomo\Tests\Unit;

use October\Rain\Extension\ExtensionBase;

/** Gives a model an address from outside. */
class PathBehavior extends ExtensionBase
{
    public function behaviorPath(): string
    {
        return '/behavior';
    }
}
