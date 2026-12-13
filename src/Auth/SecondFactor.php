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

use Flarum\Post\Exception\FloodingException;
use Flarum\User\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Um segundo fator que outra extensão dá à conta (o app autenticador da
 * ianm/twofactor, por exemplo). O código do e-mail sozinho não entra numa
 * conta que tem um: ele é pedido depois, como no login com senha.
 */
interface SecondFactor
{
    public function required(User $user): bool;

    /**
     * @throws FloodingException tentativas demais para esta conta ou este IP
     */
    public function verify(User $user, #[\SensitiveParameter] string $code, ServerRequestInterface $request): bool;

    /**
     * Conta que nunca confirmou o e-mail: o segundo fator foi posto por quem a
     * criou, que pode não ser o dono do endereço.
     */
    public function forget(User $user): void;
}
