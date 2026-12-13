<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Forum\Controller;

use Flarum\Http\RememberAccessToken;
use Flarum\Http\Rememberer;
use Flarum\Locale\TranslatorInterface;
use Flarum\Post\Exception\FloodingException;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramon\MagicLink\Auth\MagicSignIn;
use Ramon\MagicLink\Token\InvalidMagicTokenException;

/**
 * POST /magic-link/two-factor: o código do app autenticador, depois do código
 * ou do link do e-mail, para contas com segundo fator.
 */
class SecondFactorController implements RequestHandlerInterface
{
    public function __construct(
        protected MagicSignIn $signIn,
        protected Rememberer $rememberer,
        protected TranslatorInterface $translator
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $code = Arr::get((array) $request->getParsedBody(), 'code', '');
        $code = is_string($code) ? preg_replace('/\s+/', '', $code) ?? '' : '';

        try {
            $result = $this->signIn->completeSecondFactor($code, $request);
        } catch (InvalidMagicTokenException) {
            // O modal volta ao e-mail: o código de lá já foi gasto.
            return $this->error(422, 'magic_link_two_factor_expired', 'ramon-magic-link.forum.two_factor.expired_message');
        } catch (FloodingException) {
            return $this->error(429, 'too_many_requests', 'ramon-magic-link.forum.two_factor.too_many_attempts_message');
        }

        if ($result === null) {
            return $this->error(422, 'validation_error', 'ramon-magic-link.forum.two_factor.invalid_message');
        }

        $response = new JsonResponse($result->toArray());

        if ($result->accessToken instanceof RememberAccessToken) {
            $response = $this->rememberer->remember($response, $result->accessToken);
        }

        return $response;
    }

    /**
     * No formato de erro da API: o FormModal mostra a mensagem.
     */
    protected function error(int $status, string $code, string $key): ResponseInterface
    {
        return new JsonResponse([
            'errors' => [[
                'status' => (string) $status,
                'code' => $code,
                'detail' => $this->translator->trans($key),
                'source' => ['pointer' => '/data/attributes/twoFactorCode'],
            ]],
        ], $status);
    }
}
