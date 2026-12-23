<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Tests\Unit;

use Cartwright\ImapMcp\Auth\OAuth\LoginPage;
use Cartwright\ImapMcp\Mail\Address;
use Cartwright\ImapMcp\Mail\Mime\ReplyQuote;
use Cartwright\ImapMcp\Messages;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

#[CoversClass(Messages::class)]
#[CoversClass(LoginPage::class)]
#[CoversClass(ReplyQuote::class)]
final class MessagesTest extends TestCase
{
    public function testJapaneseIsTheDefault(): void
    {
        self::assertSame('ja', (new Messages())->language);
        self::assertSame('ログイン', (new Messages())->get('sign_in'));
        self::assertSame(ReplyQuote::TRUNCATED_MARK, (new Messages())->get('quote_truncated'));

        $page = LoginPage::form('Claude', 'claude.ai', 'https://claude.ai', 'pim_rq_x')->body;
        self::assertStringContainsString('<html lang="ja">', $page);
        self::assertStringContainsString('<h1>メールアカウントでログイン</h1>', $page);
        self::assertStringContainsString(
            '<p><strong>Claude</strong> がこのメールボックスへのアクセスを求めています。'
            . 'ログインすると <strong>claude.ai</strong> に戻ります。</p>',
            $page,
        );
        self::assertStringContainsString('Claude には渡されません。', $page);
        self::assertStringContainsString('<button type="submit">ログイン</button>', $page);
    }

    public function testEveryLanguageHasTheSameKeys(): void
    {
        /** @var array<string, array<string, string>> $text */
        $text = (new ReflectionClassConstant(Messages::class, 'TEXT'))->getValue();

        self::assertSame(Messages::LANGUAGES, array_keys($text));
        $keys = array_keys($text['ja']);
        foreach (Messages::LANGUAGES as $language) {
            self::assertSame($keys, array_keys($text[$language]), $language);
            foreach ($keys as $key) {
                self::assertNotSame('', (new Messages($language))->get($key), "{$language}.{$key}");
            }
        }
        foreach ($keys as $key) {
            self::assertDoesNotMatchRegularExpression(
                '/[\p{Han}\p{Hiragana}\p{Katakana}]/u',
                $text['en'][$key],
                "en.{$key} is in English",
            );
        }
    }

    public function testUnknownKeyIsReturnedAsIs(): void
    {
        self::assertSame('no_such_key', (new Messages('en'))->get('no_such_key'));
    }

    public function testUnknownLanguageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Messages('fr');
    }

    public function testEnglishLoginPageEscapesValues(): void
    {
        $response = LoginPage::form(
            'Claude <b>',
            'claude.ai',
            'https://claude.ai',
            'pim_rq_x',
            'a"b@example.com',
            'The email address or password is not correct.',
            400,
            new Messages('en'),
        );
        self::assertStringContainsString('<html lang="en">', $response->body);
        self::assertStringContainsString('Sign in with your email account', $response->body);
        self::assertStringContainsString('<strong>Claude &lt;b&gt;</strong> is asking', $response->body);
        self::assertStringContainsString('value="a&quot;b@example.com"', $response->body);
        self::assertStringNotContainsString('<b>', $response->body);
        self::assertStringNotContainsString('ログイン', $response->body);
    }

    public function testEnglishErrorPage(): void
    {
        $response = LoginPage::error('This app is not registered with this server.', 400, new Messages('en'));
        self::assertSame(400, $response->status);
        self::assertStringContainsString('Sign-in cannot continue', $response->body);
    }

    public function testEnglishQuoteHeaderLikeGmail(): void
    {
        $date = new DateTimeImmutable('2026-11-19T15:51:00+00:00');
        $from = [new Address('taro@example.com', 'Taro Yamada')];
        $zone = new DateTimeZone('America/New_York');

        self::assertSame(
            'On Thu, Nov 19, 2026 at 10:51 AM Taro Yamada <taro@example.com> wrote:',
            ReplyQuote::header($date, $from, $zone, 'en'),
        );
        self::assertSame('Taro Yamada <taro@example.com> wrote:', ReplyQuote::header(null, $from, $zone, 'en'));
        self::assertSame('On Thu, Nov 19, 2026 at 10:51 AM wrote:', ReplyQuote::header($date, [], $zone, 'en'));
        self::assertSame(
            'On Fri, Nov 20, 2026 at 12:51 AM taro@example.com wrote:',
            ReplyQuote::header($date, [new Address('taro@example.com')], new DateTimeZone('Asia/Tokyo'), 'en'),
            'the timezone of runtime.timezone, 12-hour clock, no display name',
        );
        self::assertNull(ReplyQuote::header(null, [], $zone, 'en'));
    }

    public function testJapaneseQuoteHeaderIsUnchangedByDefault(): void
    {
        $date = new DateTimeImmutable('2026-11-19T01:51:00+00:00');
        $from = [new Address('taro@example.com', '山田 太郎')];
        $zone = new DateTimeZone('Asia/Tokyo');

        $expected = '2026年11月19日(木) 10:51 山田 太郎 <taro@example.com>:';
        self::assertSame($expected, ReplyQuote::header($date, $from, $zone));
        self::assertSame($expected, ReplyQuote::header($date, $from, $zone, 'ja'));
        self::assertSame(
            "返信\n\n{$expected}\n\n> 元\n（以下省略）\n",
            ReplyQuote::apply('返信', '元', true, $date, $from, $zone),
        );
    }

    public function testEnglishQuoteEndsWithTheEnglishTruncationMark(): void
    {
        $body = ReplyQuote::apply('Thanks', 'original', true, null, [], new DateTimeZone('UTC'), new Messages('en'));
        self::assertSame("Thanks\n\n> original\n[...]\n", $body);
    }
}
