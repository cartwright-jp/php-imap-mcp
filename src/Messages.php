<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp;

use InvalidArgumentException;

/**
 * Text shown to people: the login page and its errors, and the header of a quoted reply (config.php
 * runtime.language). Tool results and log lines stay in English for the AI and the administrator.
 */
final class Messages
{
    public const LANGUAGES = ['ja', 'en'];

    private const TEXT = [
        'ja' => [
            'https_required' => 'HTTPS（https://）で開いてください。',
            'too_many' => '試行回数が多すぎます。しばらくしてからやり直してください。',
            'unreachable' => 'メールサーバーに接続できません。しばらくしてからやり直してください。',
            'repeated_parameter' => 'リクエストが正しくありません（パラメータが重複しています）。',
            'unknown_client' => '登録されていないクライアントです。',
            'redirect_mismatch' => 'リダイレクト先が登録されたものと一致しません。',
            'login_expired' => 'ログインの有効期限が切れました。',
            'browser_check_failed' => 'ブラウザの確認に失敗しました（Cookie を有効にしてください）。',
            'address_not_allowed' => 'このメールアドレスではログインできません。',
            'bad_credentials' => 'メールアドレスまたはパスワードが正しくありません。',
            'login_title' => 'ログイン',
            'login_heading' => 'メールアカウントでログイン',
            'login_intro' => '<strong>%1$s</strong> がこのメールボックスへのアクセスを求めています。'
                . 'ログインすると <strong>%2$s</strong> に戻ります。',
            'email' => 'メールアドレス',
            'password' => 'パスワード',
            'sign_in' => 'ログイン',
            'login_note' => 'パスワードはこのサーバーとメールサーバーの間でだけ使われ、%1$s には渡されません。'
                . 'このサーバーからメールが送信されることはありません。',
            'error_title' => 'エラー',
            'error_heading' => 'ログインを続けられません',
            'error_retry' => '接続元のアプリに戻り、最初からやり直してください。',
            'quote_truncated' => '（以下省略）',
        ],
        'en' => [
            'https_required' => 'Open this page over HTTPS (https://).',
            'too_many' => 'Too many attempts. Wait a while and try again.',
            'unreachable' => 'Cannot connect to the mail server. Wait a while and try again.',
            'repeated_parameter' => 'The request is not valid (a parameter is repeated).',
            'unknown_client' => 'This app is not registered with this server.',
            'redirect_mismatch' => 'The return address does not match the registered one.',
            'login_expired' => 'The sign-in page has expired.',
            'browser_check_failed' => 'The browser check failed (cookies must be enabled).',
            'address_not_allowed' => 'This email address cannot sign in here.',
            'bad_credentials' => 'The email address or password is not correct.',
            'login_title' => 'Sign in',
            'login_heading' => 'Sign in with your email account',
            'login_intro' => '<strong>%1$s</strong> is asking for access to this mailbox. '
                . 'After you sign in, you go back to <strong>%2$s</strong>.',
            'email' => 'Email address',
            'password' => 'Password',
            'sign_in' => 'Sign in',
            'login_note' => 'Your password is used only between this server and your mail server, and is never '
                . 'given to %1$s. This server never sends email.',
            'error_title' => 'Error',
            'error_heading' => 'Sign-in cannot continue',
            'error_retry' => 'Go back to the app you came from and start again.',
            'quote_truncated' => '[...]',
        ],
    ];

    public function __construct(public readonly string $language = 'ja')
    {
        if (!in_array($language, self::LANGUAGES, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported language: %s', $language));
        }
    }

    public function get(string $key): string
    {
        return self::TEXT[$this->language][$key] ?? self::TEXT['ja'][$key] ?? $key;
    }
}
