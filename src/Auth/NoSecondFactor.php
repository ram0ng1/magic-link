<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Auth;

use Flarum\User\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sem extensão de segundo fator: o código do e-mail basta.
 */
class NoSecondFactor implements SecondFactor
{
    public function required(User $user): bool
    {
        return false;
    }

    public function verify(User $user, #[\SensitiveParameter] string $code, ServerRequestInterface $request): bool
    {
        return false;
    }

    public function forget(User $user): void
    {
    }
}
