import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Button from 'flarum/common/components/Button';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import type ItemList from 'flarum/common/utils/ItemList';

import {
  addCodeFields,
  addSecondFactorFields,
  codeFirst,
  createState,
  honeypotField,
  passwordless,
  recaptchaErrorAlert,
  recaptchaIsCheckbox,
  recaptchaParams,
  recaptchaReset,
  requestCode,
  resentAlert,
  secondFactorExpired,
  submitButton,
  verifyCode,
  verifySecondFactor,
} from '../utils/magicLink';

/**
 * O login por e-mail dentro do LogInModal do core (o Avocado envolve o
 * content() dele e o Canela o desenha na página /login): só os campos e o
 * envio mudam.
 *
 * - Sem senha: e-mail ou nome de usuário → código.
 * - Com a senha permitida no admin: o formulário de senha de sempre, com um
 *   link embaixo do e-mail que manda o código; ou, com "pedir primeiro o
 *   código", o contrário: e-mail → código, com um link para usar a senha.
 * - Conta com app autenticador (ianm/twofactor): depois do código, o do app.
 *
 * LogInModal é carregado sob demanda no 2.x, então é estendido pelo caminho do módulo.
 */
export default function extendLogInModal() {
  extend('flarum/forum/components/LogInModal', 'oninit', function (this: any) {
    this.magicLink = createState();

    // "Entrar com minha senha" no modo código primeiro.
    this.magicLinkWithPassword = false;

    // O passo do app autenticador; o link do e-mail e o cadastro abrem o modal já nele.
    this.magicLinkTwoFactor = !!this.attrs.magicLinkTwoFactor;
    this.magicLinkTwoFactorCode = Stream('');

    // O formulário pede só o e-mail e manda o código (sem senha, ou código primeiro).
    this.magicLinkCodeMode = () => passwordless() || (codeFirst() && !this.magicLinkWithPassword);

    this.magicLinkStartTwoFactor = () => {
      this.magicLinkTwoFactor = true;
      this.magicLinkTwoFactorCode('');
      this.loading = false;

      m.redraw.sync();
      this.$('[name=magicLinkTwoFactorCode]').trigger('focus');
    };

    this.magicLinkSend = (resend: boolean) => {
      const state = this.magicLink;

      // Com o checkbox da fof/recaptcha, um novo código pede o captcha de novo: volta ao e-mail.
      if (resend && recaptchaIsCheckbox(this, 'signin')) {
        state.ref = null;
        this.alertAttrs = { type: 'warning', content: app.translator.trans('ramon-magic-link.forum.recaptcha.resend_text') };
        return;
      }

      const identification = resend ? state.email : this.identification().trim();

      this.loading = true;
      this.alertAttrs = null;

      recaptchaParams(this, 'signin')
        .catch(() => {
          this.alertAttrs = recaptchaErrorAlert();
          throw new Error('recaptcha');
        })
        .then((captcha) => requestCode(state, { type: 'signin', identification, remember: this.remember(), ...captcha }, this.onerror.bind(this)))
        .then(
          () => {
            state.email = identification;
            this.loading = false;

            if (resend) this.alertAttrs = resentAlert();

            m.redraw.sync();
            this.$('[name=code]').trigger('focus');
          },
          () => {
            recaptchaReset(this, 'signin');
            this.loaded();
          }
        );
    };
  });

  extend('flarum/forum/components/LogInModal', 'fields', function (this: any, items: ItemList<Mithril.Children>) {
    const state = this.magicLink;

    if (this.magicLinkTwoFactor) {
      ['identification', 'password', 'remember', 'canelaForgot', 'recaptcha'].forEach((key) => items.remove(key));

      addSecondFactorFields(items, this.magicLinkTwoFactorCode, this.loading);
    } else if (state.ref) {
      // O "Esqueci minha senha" que o Canela põe no formulário.
      ['identification', 'password', 'remember', 'canelaForgot'].forEach((key) => items.remove(key));

      // O checkbox da fof/recaptcha já foi usado; o invisível e o v3 ficam para o reenvio.
      if (recaptchaIsCheckbox(this, 'signin')) items.remove('recaptcha');

      addCodeFields(items, state, {
        type: 'signin',
        loading: this.loading,
        onResend: () => this.magicLinkSend(true),
        onChangeEmail: () => {
          state.ref = null;
          this.alertAttrs = null;
        },
      });
    } else {
      items.add('magicLinkHoneypot', honeypotField(state), -100);

      if (passwordless()) {
        items.remove('password');
        items.remove('canelaForgot');
      } else if (this.magicLinkCodeMode()) {
        items.remove('password');
        items.remove('canelaForgot');

        // Embaixo do e-mail, como o link do código no modo senha primeiro.
        items.add(
          'magicLinkUsePassword',
          <div className="Form-group MagicLink-useCode">
            <Button
              className="Button Button--text Button--link"
              type="button"
              disabled={this.loading}
              onclick={() => {
                this.magicLinkWithPassword = true;
                this.alertAttrs = null;

                m.redraw.sync();
                this.$('[name=password]').trigger('focus');
              }}
            >
              {app.translator.trans('ramon-magic-link.forum.log_in.use_password_link')}
            </Button>
          </div>,
          25
        );
      } else if (items.has('identification')) {
        // Entre o e-mail e a senha (prioridades 30 e 20 no core).
        items.add(
          'magicLinkUseCode',
          <div className="Form-group MagicLink-useCode">
            <Button className="Button Button--text Button--link" type="button" onclick={() => this.magicLinkSend(false)} disabled={this.loading}>
              {app.translator.trans('ramon-magic-link.forum.log_in.use_code_link')}
            </Button>
          </div>,
          25
        );
      }
    }

    // Outra extensão (o modo só OAuth da fof/oauth, por exemplo) pode ter tirado o botão.
    if (items.has('submit') && (this.magicLinkTwoFactor || state.ref || this.magicLinkCodeMode())) {
      const key = this.magicLinkTwoFactor
        ? 'ramon-magic-link.forum.two_factor.submit_button'
        : state.ref
          ? 'ramon-magic-link.forum.code.submit_button'
          : 'ramon-magic-link.forum.log_in.submit_button';

      items.setContent('submit', submitButton(key, this.loading));
    }
  });

  // Sem senha, o "Esqueci minha senha" do rodapé some pelo CSS. A classe não
  // pode mudar com o modal aberto: o Mithril tiraria o `in` da animação e o
  // modal ficaria transparente (no passo do código o CSS usa :has()).
  override('flarum/forum/components/LogInModal', 'className', function (this: any, original: () => string) {
    return passwordless() ? `${original()} MagicLink--code` : original();
  });

  override('flarum/forum/components/LogInModal', 'onsubmit', function (this: any, original: (e: SubmitEvent) => void, e: any) {
    if (!this.magicLinkTwoFactor && !this.magicLink.ref && !this.magicLinkCodeMode()) return original(e);

    e.preventDefault();

    if (this.magicLinkTwoFactor) {
      this.loading = true;
      this.alertAttrs = null;

      verifySecondFactor(this.magicLinkTwoFactorCode().trim(), (error) => {
        // O código do e-mail já foi gasto: volta ao começo para pedir outro.
        if (secondFactorExpired(error)) {
          this.magicLinkTwoFactor = false;
          this.magicLink.ref = null;
        }

        this.onerror(error);
      }).then(
        () => window.location.reload(),
        () => {
          this.loaded();
          this.$('[name=magicLinkTwoFactorCode]').trigger('select');
        }
      );
      return;
    }

    if (!this.magicLink.ref) {
      this.magicLinkSend(false);
      return;
    }

    this.loading = true;
    this.alertAttrs = null;

    // O código de login só entra em conta que já existe.
    verifyCode(this.magicLink, this.onerror.bind(this)).then((result) => {
      if (result.action === 'two_factor') {
        this.magicLinkStartTwoFactor();
        return;
      }

      window.location.reload();
    }, this.loaded.bind(this));
  });

  // O core seleciona a senha quando o e-mail já vem preenchido; sem senha ela não existe.
  override('flarum/forum/components/LogInModal', 'onready', function (this: any, original: () => void) {
    if (this.magicLinkTwoFactor) return this.$('[name=magicLinkTwoFactorCode]').trigger('focus');
    if (this.magicLink.ref) return this.$('[name=code]').trigger('focus');
    if (!this.magicLinkCodeMode()) return original();

    this.$('[name=identification]').trigger('select');
  });
}
