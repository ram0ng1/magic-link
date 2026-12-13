<?php

/*
 * This file is part of ramon/magic-link.
 *
 * Copyright (c) 2026 Ramon Guilherme.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\MagicLink\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;
use Ramon\MagicLink\Auth\MagicSignIn;
use Ramon\MagicLink\Tests\integration\MagicLinkTestCase;
use Ramon\MagicLink\Tests\Support\FakeSecondFactor;
use Ramon\MagicLink\Tests\Support\FakeSecondFactorProvider;

/**
 * Conta com segundo fator (o app autenticador da ianm/twofactor): o código ou
 * o link do e-mail sozinho não entra.
 */
class SecondFactorTest extends MagicLinkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FakeSecondFactor::$users = [2];

        $this->extend(
            (new Extend\Csrf())->exemptRoute('magic-link.two-factor'),
            (new Extend\ServiceProvider())->register(FakeSecondFactorProvider::class)
        );
    }

    public function test_codigo_do_email_pede_o_do_app_e_so_entra_com_ele(): void
    {
        $verify = $this->verifyFor('normal', true);

        $this->assertSame(200, $verify->getStatusCode(), (string) $verify->getBody());
        $this->assertSame(['action' => 'two_factor'], $this->json($verify));
        $this->assertSame(0, AccessToken::query()->count());

        $wrong = $this->secondFactor('000000', $verify);
        $this->assertSame(422, $wrong->getStatusCode());
        $this->assertSame('validation_error', $this->json($wrong)['errors'][0]['code']);
        $this->assertSame(0, AccessToken::query()->count());

        $right = $this->secondFactor(FakeSecondFactor::CODE, $verify);
        $this->assertSame(200, $right->getStatusCode(), (string) $right->getBody());
        $this->assertSame(['action' => 'login'], $this->json($right));
        $this->assertStringContainsString('flarum_remember=', implode(';', $right->getHeader('Set-Cookie')));
        $this->assertSame(1, AccessToken::query()->where('user_id', 2)->count());

        // O login pendente acaba com a entrada.
        $this->assertSame('magic_link_two_factor_expired', $this->json($this->secondFactor(FakeSecondFactor::CODE, $verify))['errors'][0]['code']);
    }

    public function test_sem_codigo_do_email_nao_ha_o_que_completar(): void
    {
        $response = $this->secondFactor(FakeSecondFactor::CODE);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('magic_link_two_factor_expired', $this->json($response)['errors'][0]['code']);
        $this->assertSame(0, FakeSecondFactor::$checks);
        $this->assertSame(0, AccessToken::query()->count());
    }

    public function test_cinco_erros_encerram_o_login_pendente(): void
    {
        $verify = $this->verifyFor('normal');

        for ($i = 0; $i < MagicSignIn::PENDING_MAX_ATTEMPTS; $i++) {
            $this->assertSame('validation_error', $this->json($this->secondFactor('000000', $verify))['errors'][0]['code']);
        }

        $response = $this->secondFactor(FakeSecondFactor::CODE, $verify);

        $this->assertSame('magic_link_two_factor_expired', $this->json($response)['errors'][0]['code']);
        $this->assertSame(0, AccessToken::query()->count());
    }

    public function test_login_pendente_vence_em_10_minutos(): void
    {
        $verify = $this->verifyFor('normal');

        Carbon::setTestNow(Carbon::now()->addMinutes(MagicSignIn::PENDING_MINUTES + 1));

        try {
            $response = $this->secondFactor(FakeSecondFactor::CODE, $verify);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('magic_link_two_factor_expired', $this->json($response)['errors'][0]['code']);
        $this->assertSame(0, AccessToken::query()->count());
    }

    public function test_link_do_email_volta_ao_forum_pedindo_o_codigo_do_app(): void
    {
        $this->requestCode(['identification' => 'normal']);
        $issued = $this->lastIssued();

        $link = $this->send($this->request('POST', '/magic-link/'.$issued->token));

        $this->assertSame(302, $link->getStatusCode());
        $this->assertSame(0, AccessToken::query()->count());

        $forum = (string) $this->send($this->request('GET', '/', ['cookiesFrom' => $link]))->getBody();
        $this->assertStringContainsString('magicLinkTwoFactor', $forum);

        $right = $this->secondFactor(FakeSecondFactor::CODE, $link);
        $this->assertSame(['action' => 'login'], $this->json($right));
        $this->assertSame(1, AccessToken::query()->where('user_id', 2)->count());
    }

    public function test_conta_sem_segundo_fator_entra_direto(): void
    {
        FakeSecondFactor::$users = [];

        $this->assertSame(['action' => 'login'], $this->json($this->verifyFor('normal')));
        $this->assertSame(1, AccessToken::query()->count());
    }

    public function test_conta_nunca_confirmada_perde_o_segundo_fator_de_quem_a_criou(): void
    {
        // O banco só existe depois que o app sobe.
        $this->app();
        User::query()->whereKey(2)->update(['is_email_confirmed' => false]);

        $this->assertSame(['action' => 'login'], $this->json($this->verifyFor('normal')));
        $this->assertSame([], FakeSecondFactor::$users);
        $this->assertSame(1, AccessToken::query()->count());
    }

    protected function verifyFor(string $identification, bool $remember = false): ResponseInterface
    {
        $this->requestCode(['identification' => $identification, 'remember' => $remember]);
        $issued = $this->lastIssued();

        return $this->verify($issued->model->ref, $issued->code);
    }

    protected function secondFactor(string $code, ?ResponseInterface $cookiesFrom = null): ResponseInterface
    {
        $options = ['json' => ['code' => $code]];

        if ($cookiesFrom !== null) {
            $options['cookiesFrom'] = $cookiesFrom;
        }

        return $this->send($this->request('POST', '/magic-link/two-factor', $options));
    }
}
