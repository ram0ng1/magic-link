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

use Flarum\Post\Exception\FloodingException;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\ServerRequestInterface;
use Ramon\MagicLink\Auth\SecondFactor;

/**
 * O app autenticador da ianm/twofactor (2.0 e 2.1). As classes dela vão por
 * nome, porque ela é opcional e não está nas dependências de desenvolvimento.
 */
class IanMSecondFactor implements SecondFactor
{
    protected const TOTP = 'IanM\\TwoFactor\\Contracts\\TotpInterface';

    // Só na 2.1: o limite por conta e por IP que ela usa no próprio login.
    protected const THROTTLER = 'IanM\\TwoFactor\\Services\\CodeVerificationThrottler';

    public function __construct(
        protected Container $container
    ) {
    }

    public function required(User $user): bool
    {
        $twoFactor = $this->twoFactorOf($user);

        return $twoFactor !== null && $twoFactor->is_active;
    }

    public function verify(User $user, #[\SensitiveParameter] string $code, ServerRequestInterface $request): bool
    {
        $twoFactor = $this->twoFactorOf($user);

        if ($code === '' || $twoFactor === null || ! $twoFactor->is_active) {
            return false;
        }

        $throttler = class_exists(self::THROTTLER) ? $this->container->make(self::THROTTLER) : null;

        if ($throttler && ! $throttler->attempt($user, $request)) {
            throw new FloodingException();
        }

        // Aceita também os códigos de backup, como o login com senha.
        if (! $this->container->make(self::TOTP)->verify($twoFactor->secret, $code, $user)) {
            return false;
        }

        $throttler?->succeeded($user, $request);

        return true;
    }

    public function forget(User $user): void
    {
        $this->twoFactorOf($user)?->delete();
        $user->unsetRelation('twoFactor');
    }

    protected function twoFactorOf(User $user): mixed
    {
        // A relação é da ianm/twofactor (Extend\Model): com ela desligada, não existe.
        return $user->id === null ? null : $user->getAttribute('twoFactor');
    }
}
