<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Tests\Support;

use Flarum\User\User;
use Psr\Http\Message\ServerRequestInterface;
use Ramon\MagicLink\Auth\SecondFactor;

/**
 * Um segundo fator de mentira: as contas da lista têm um, e o código certo é 123456.
 */
class FakeSecondFactor implements SecondFactor
{
    public const CODE = '123456';

    /** @var list<int> */
    public static array $users = [];

    public static int $checks = 0;

    public function required(User $user): bool
    {
        return in_array($user->id, self::$users, true);
    }

    public function verify(User $user, #[\SensitiveParameter] string $code, ServerRequestInterface $request): bool
    {
        self::$checks++;

        return $this->required($user) && $code === self::CODE;
    }

    public function forget(User $user): void
    {
        self::$users = array_values(array_diff(self::$users, [$user->id]));
    }
}
