<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Forum;

use Flarum\Frontend\Document;
use Illuminate\Contracts\Session\Session;
use Psr\Http\Message\ServerRequestInterface;
use Ramon\MagicLink\Auth\MagicSignIn;

/**
 * Leva para o fórum, uma vez só, o cadastro começado pelo link do e-mail:
 * o JS abre o SignUpModal com o token e o e-mail já confirmado. Do mesmo
 * jeito, o login pelo link que ainda pede o código do app autenticador.
 */
class RegistrationPayload
{
    public function __invoke(Document $document, ServerRequestInterface $request): void
    {
        $session = $request->getAttribute('session');

        if (! $session instanceof Session) {
            return;
        }

        if ($session->has('magic-link.registration')) {
            $document->payload['magicLinkRegistration'] = $session->remove('magic-link.registration');
        }

        // Uma vez só; o login pendente continua na sessão até o código do app.
        if ($session->pull(MagicSignIn::PENDING_SHOW_KEY) && $session->has(MagicSignIn::PENDING_KEY)) {
            $document->payload['magicLinkTwoFactor'] = true;
        }
    }
}
