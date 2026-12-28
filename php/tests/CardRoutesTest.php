<?php
declare(strict_types=1);

namespace Tds\Ext\Tools\Tests;

use DI\Container;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tds\Ext\Tools\ToolsModule;
use Tds\Frontend\Contract\ModuleRegistry;
use Tds\Frontend\Contract\UserContext;

/**
 * The digital business card's server-side guarantees, through the real routes:
 * only the entitled user stores a card, a taken address is refused and never
 * overwritten, unsafe links never reach storage, and the public read shows a
 * card only while its owner still has the premium (or saved it as admin).
 */
final class CardRoutesTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->sqliteCreateFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
        $this->pdo->exec('CREATE TABLE tools_config (tool_id TEXT PRIMARY KEY, slug TEXT, name TEXT, category TEXT, enabled INTEGER, requires_login INTEGER, is_premium INTEGER, price_cents INTEGER, sort_order INTEGER, blog_slug TEXT)');
        $this->pdo->exec('CREATE TABLE tools_tier (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT UNIQUE, name TEXT, name_en TEXT, tagline TEXT, tagline_en TEXT, features TEXT, features_en TEXT, price_cents INTEGER, tool_ids TEXT, active INTEGER DEFAULT 1, highlight INTEGER DEFAULT 0, sort_order INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec('CREATE TABLE tools_subscription (id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER, tier_id INTEGER, stripe_subscription_id TEXT UNIQUE, stripe_customer_id TEXT, status TEXT, current_period_end TEXT, cancel_at_period_end INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec('CREATE TABLE tools_entitlement (id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER, tool_id TEXT, status TEXT DEFAULT \'active\', source_stripe_id TEXT, expires_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(app_user_id, tool_id))');
        $this->pdo->exec('CREATE TABLE tools_card_page (id INTEGER PRIMARY KEY AUTOINCREMENT, app_user_id INTEGER NOT NULL UNIQUE, slug TEXT NOT NULL UNIQUE, published INTEGER NOT NULL DEFAULT 0, owner_is_admin INTEGER NOT NULL DEFAULT 0, data TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    }

    private function call(UserContext $user, string $method, string $path, ?array $body = null): array
    {
        $container = new Container();
        $container->set(UserContext::class, $user);
        $container->set(PDO::class, $this->pdo);
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        (new ModuleRegistry([new ToolsModule()]))->registerAll($app);

        $req = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $req = $req->withHeader('Content-Type', 'application/json');
            $req->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
            $req->getBody()->rewind();
        }
        /** @var ResponseInterface $res */
        $res = $app->handle($req);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true), $res];
    }

    private function entitle(int $userId = 1): void
    {
        $this->pdo->exec("INSERT INTO tools_entitlement (app_user_id, tool_id, status) VALUES ({$userId}, 'digital-businesscard', 'active')");
    }

    private function card(string $slug = 'baeckerei-meyer', bool $published = true): array
    {
        return ['slug' => $slug, 'published' => $published, 'data' => [
            'name' => 'Anna Meyer',
            'role' => 'Inhaberin',
            'phone' => '+49 40 123456',
            'email' => 'anna@example.org',
            'website' => 'https://example.org/',
            'pages' => [['label' => 'Speisekarte', 'url' => 'https://example.org/karte']],
            'profiles' => [['kind' => 'instagram', 'url' => 'https://instagram.com/meyer']],
        ]];
    }

    public function testOnlyEntitledUsersStoreACard(): void
    {
        self::assertSame(401, $this->call(new FakeUser(), 'PUT', '/tools/cards/mine', $this->card())[0]);
        [$status, $body] = $this->call(new FakeUser(auth: true), 'PUT', '/tools/cards/mine', $this->card());
        self::assertSame(403, $status);
        self::assertSame('premium_required', $body['code']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM tools_card_page')->fetchColumn());
    }

    public function testEntitledUsersSaveLoadAndDeleteTheirCard(): void
    {
        $this->entitle();
        $user = new FakeUser(auth: true);
        [$status, $body] = $this->call($user, 'PUT', '/tools/cards/mine', $this->card());
        self::assertSame(200, $status);
        self::assertSame('baeckerei-meyer', $body['card']['slug']);
        self::assertSame('navy', $body['card']['data']['theme']);
        self::assertSame('Anna Meyer', $this->call($user, 'GET', '/tools/cards/mine')[1]['card']['data']['name']);

        self::assertTrue($this->call($user, 'DELETE', '/tools/cards/mine')[1]['deleted']);
        self::assertNull($this->call($user, 'GET', '/tools/cards/mine')[1]['card']);
    }

    public function testATakenAddressIsRefusedAndNeverOverwritten(): void
    {
        $this->entitle();
        $this->pdo->exec("INSERT INTO tools_card_page (app_user_id, slug, published, data) VALUES (2, 'baeckerei-meyer', 1, '{\"name\":\"Fremd\"}')");
        [$status, $body] = $this->call(new FakeUser(auth: true), 'PUT', '/tools/cards/mine', $this->card());
        self::assertSame(409, $status);
        self::assertSame('slug_taken', $body['code']);
        [, $check] = $this->call(new FakeUser(auth: true), 'GET', '/tools/cards/slug?slug=baeckerei-meyer');
        self::assertFalse($check['available']);
        self::assertSame('slug_taken', $check['code']);
        self::assertStringContainsString('Fremd', (string) $this->pdo->query("SELECT data FROM tools_card_page WHERE app_user_id = 2")->fetchColumn());
    }

    public function testUnsafeLinksAndReservedAddressesNeverReachStorage(): void
    {
        $this->entitle();
        $user = new FakeUser(auth: true);
        foreach (['javascript:alert(1)', 'http://example.org/', 'data:text/html,x', 'https://user:pw@example.org/'] as $url) {
            $card = $this->card();
            $card['data']['website'] = $url;
            self::assertSame(422, $this->call($user, 'PUT', '/tools/cards/mine', $card)[0], $url);
        }
        foreach (['admin', 'tracht-digital', 'tds-shop', 'a', 'mit_unterstrich', 'zwei--striche'] as $slug) {
            self::assertSame(422, $this->call($user, 'PUT', '/tools/cards/mine', $this->card($slug))[0], $slug);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM tools_card_page')->fetchColumn());
    }

    public function testAnAddressIsStoredInLowerCase(): void
    {
        $this->entitle();
        [$status, $body] = $this->call(new FakeUser(auth: true), 'PUT', '/tools/cards/mine', $this->card('Baeckerei-Meyer'));
        self::assertSame(200, $status);
        self::assertSame('baeckerei-meyer', $body['card']['slug']);
    }

    public function testThePublicReadFollowsPublishingAndTheOwnersPremium(): void
    {
        $this->entitle();
        $user = new FakeUser(auth: true);
        $this->call($user, 'PUT', '/tools/cards/mine', $this->card(published: false));
        self::assertSame(404, $this->call(new FakeUser(), 'GET', '/tools/card?slug=baeckerei-meyer')[0]);

        $this->call($user, 'PUT', '/tools/cards/mine', $this->card());
        [$status, $body, $res] = $this->call(new FakeUser(), 'GET', '/tools/card?slug=baeckerei-meyer');
        self::assertSame(200, $status);
        self::assertSame('Anna Meyer', $body['card']['data']['name']);
        self::assertArrayNotHasKey('app_user_id', $body['card']);
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));

        // The subscription ends: the card goes offline without anyone touching it.
        $this->pdo->exec('DELETE FROM tools_entitlement');
        self::assertSame(404, $this->call(new FakeUser(), 'GET', '/tools/card?slug=baeckerei-meyer')[0]);
    }

    public function testAnOwnerReadsAndDeletesTheCardAfterTheSubscriptionEnded(): void
    {
        $this->entitle();
        $user = new FakeUser(auth: true);
        $this->call($user, 'PUT', '/tools/cards/mine', $this->card());
        $this->pdo->exec('DELETE FROM tools_entitlement');

        self::assertSame(403, $this->call($user, 'PUT', '/tools/cards/mine', $this->card())[0]);
        self::assertSame('Anna Meyer', $this->call($user, 'GET', '/tools/cards/mine')[1]['card']['data']['name']);
        [$status, $body] = $this->call($user, 'DELETE', '/tools/cards/mine');
        self::assertSame(200, $status);
        self::assertTrue($body['deleted']);
        self::assertSame(401, $this->call(new FakeUser(), 'DELETE', '/tools/cards/mine')[0]);
    }

    public function testAnAdminsCardStaysOnlineWithoutASubscription(): void
    {
        $this->call(new FakeUser(auth: true, admin: true), 'PUT', '/tools/cards/mine', $this->card());
        self::assertSame(200, $this->call(new FakeUser(), 'GET', '/tools/card?slug=baeckerei-meyer')[0]);
    }
}
