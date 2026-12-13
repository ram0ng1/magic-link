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

use Carbon\Carbon;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Http\SessionAuthenticator;
use Flarum\User\Event\LoggedIn;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;
use Ramon\MagicLink\MagicLink;
use Ramon\MagicLink\Token\InvalidMagicTokenException;
use Ramon\MagicLink\Token\MagicToken;
use Ramon\MagicLink\Token\TokenProvider;

/**
 * O que acontece depois do link ou do código: entrar na conta que já existe
 * ou começar o cadastro, que termina no SignUpModal do core (assim os campos
 * de outras extensões, como os termos da fof/terms, continuam valendo).
 */
class MagicSignIn
{
    use DispatchEventsTrait;

    /** O login que espera o segundo fator, na sessão de quem usou o código. */
    public const PENDING_KEY = 'magic-link.two_factor';

    /** O link do e-mail volta para o fórum, que abre o passo do segundo fator. */
    public const PENDING_SHOW_KEY = 'magic-link.two_factor_show';

    public const PENDING_MINUTES = 10;

    /** Errou isso tudo: volta ao começo, com um código novo do e-mail. */
    public const PENDING_MAX_ATTEMPTS = 5;

    public function __construct(
        protected SessionAuthenticator $authenticator,
        protected Dispatcher $events,
        protected MagicLink $magicLink,
        protected TokenProvider $tokens,
        protected SecondFactor $secondFactor
    ) {
    }

    /**
     * @throws InvalidMagicTokenException
     */
    public function complete(MagicToken $token, ServerRequestInterface $request): MagicSignInResult
    {
        $user = $token->user_id !== null ? User::query()->find($token->user_id) : $this->findByEmail($token->email);

        // Pedido para uma conta cujo e-mail mudou depois (o link era do e-mail
        // antigo), ou cadastro depois que o admin fechou os cadastros: o token
        // não vai dar certo nunca mais, então some de vez.
        if (($user && strcasecmp($user->email, $token->email) !== 0)
            || (! $user && ($token->type !== MagicToken::TYPE_SIGNUP || ! $this->magicLink->allowsSignUp()))) {
            $this->tokens->revoke($token);

            throw new InvalidMagicTokenException();
        }

        if ($user) {
            $remember = (bool) $token->dataValue('remember');

            // Conta que nunca confirmou o e-mail perde o segundo fator no logIn().
            if ($user->is_email_confirmed && $this->secondFactor->required($user)) {
                return $this->deferLogIn($user, $remember, $request);
            }

            return $this->logIn($user, $remember, $request);
        }

        $username = $token->dataValue('username');

        $registration = RegistrationToken::generate(
            MagicLink::PROVIDER,
            $token->ref,
            ['email' => $token->email],
            ['suggested' => array_filter(['username' => is_string($username) ? $username : null])]
        );
        $registration->save();

        return MagicSignInResult::register($registration, $token->email, is_string($username) ? $username : '');
    }

    /**
     * O código do e-mail já foi gasto; só falta o do segundo fator, nesta
     * mesma sessão e por pouco tempo.
     */
    protected function deferLogIn(User $user, bool $remember, ServerRequestInterface $request): MagicSignInResult
    {
        /** @var Session $session */
        $session = $request->getAttribute('session');

        $session->put(self::PENDING_KEY, [
            'userId' => $user->id,
            'email' => $user->email,
            'remember' => $remember,
            'expiresAt' => Carbon::now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            'attempts' => 0,
        ]);

        return MagicSignInResult::twoFactor();
    }

    /**
     * O código do segundo fator. Devolve null se ele estiver errado e ainda
     * houver tentativas.
     *
     * @throws InvalidMagicTokenException nada pendente, vencido ou tentativas esgotadas
     * @throws \Flarum\Post\Exception\FloodingException
     */
    public function completeSecondFactor(#[\SensitiveParameter] string $code, ServerRequestInterface $request): ?MagicSignInResult
    {
        /** @var Session $session */
        $session = $request->getAttribute('session');
        $pending = $session->get(self::PENDING_KEY);

        if (! is_array($pending) || (int) Arr::get($pending, 'expiresAt', 0) <= Carbon::now()->getTimestamp()) {
            $session->forget(self::PENDING_KEY);

            throw new InvalidMagicTokenException();
        }

        $user = User::query()->find(Arr::get($pending, 'userId'));

        // O e-mail mudou ou o segundo fator saiu nesse meio tempo: recomeça.
        if (! $user || strcasecmp($user->email, (string) Arr::get($pending, 'email')) !== 0 || ! $this->secondFactor->required($user)) {
            $session->forget(self::PENDING_KEY);

            throw new InvalidMagicTokenException();
        }

        // Conta antes de conferir, para que pedidos ao mesmo tempo não passem do limite.
        $pending['attempts'] = (int) Arr::get($pending, 'attempts', 0) + 1;

        if ($pending['attempts'] > self::PENDING_MAX_ATTEMPTS) {
            $session->forget(self::PENDING_KEY);

            throw new InvalidMagicTokenException();
        }

        $session->put(self::PENDING_KEY, $pending);

        if (! $this->secondFactor->verify($user, $code, $request)) {
            return null;
        }

        $session->forget(self::PENDING_KEY);

        return $this->logIn($user, (bool) Arr::get($pending, 'remember'), $request);
    }

    protected function logIn(User $user, bool $remember, ServerRequestInterface $request): MagicSignInResult
    {
        // Conta que nunca confirmou o e-mail pode ter sido criada por outra
        // pessoa com o endereço de quem agora prova ser o dono. Antes de
        // confirmar, sai tudo o que dava acesso a ela: senha, sessões e logins externos.
        if (! $user->is_email_confirmed) {
            $user->password = '';
            AccessToken::query()->where('user_id', $user->id)->delete();
            $user->loginProviders()->delete();
            $this->secondFactor->forget($user);
        }

        // O código chegou no e-mail da conta: isso confirma o endereço.
        $user->activate();

        if ($this->magicLink->passwordless()) {
            $user->password = '';
        }

        $user->save();
        $this->dispatchEventsFor($user);

        $accessToken = $remember
            ? RememberAccessToken::generate($user->id)
            : SessionAccessToken::generate($user->id);

        $accessToken->touch(request: $request);

        /** @var Session $session */
        $session = $request->getAttribute('session');
        $this->authenticator->logIn($session, $accessToken);

        $this->events->dispatch(new LoggedIn($user, $accessToken));

        return MagicSignInResult::loggedIn($user, $accessToken);
    }

    protected function findByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    /**
     * O token de cadastro fica na sessão até o fórum abrir o SignUpModal, para
     * não ir na URL (histórico, Referer, logs).
     */
    public static function rememberRegistration(Session $session, MagicSignInResult $result): void
    {
        $session->put('magic-link.registration', [
            'token' => $result->registration?->token,
            'email' => $result->email,
            'username' => $result->username,
        ]);
    }
}
