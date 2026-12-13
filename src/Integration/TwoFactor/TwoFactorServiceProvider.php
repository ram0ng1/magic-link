<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Integration\TwoFactor;

use Flarum\Foundation\AbstractServiceProvider;
use Ramon\MagicLink\Auth\SecondFactor;

class TwoFactorServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(SecondFactor::class, IanMSecondFactor::class);
    }
}
