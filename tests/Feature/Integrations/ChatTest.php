<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Automation\Automations;
use App\Automation\Happened;
use App\Integrations\Chat;
use App\Integrations\ChatWebhook;
use App\Integrations\PostChatMessage;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\PublicAddress;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
 * BL-064: chat notifications through the incoming webhook address of a chat tool.
 */

const CHAT_URL = 'https://hook.example.com/services/T000/B000/not-for-the-log';

beforeEach(function () {
    // The names resolve to what the table says; the real filter of PublicAddress decides what is let through.
    $this->app->instance(PublicAddress::class, new class extends PublicAddress
    {
        protected function addresses(string $host): array
        {
            $known = ['hook.example.com' => ['93.184.215.14'], 'other.example.com' => ['93.184.215.15'], 'internal.example.com' => ['10.0.0.5'], 'loopback.example.com' => ['127.0.0.1'], 'meta.example.com' => ['169.254.169.254'], 'six.example.com' => ['fd00::1']];

            return array_values(array_filter($known[$host] ?? [], PublicAddress::isPublic(...)));
        }
    });
    Http::preventStrayRequests();
});

function chatPerson(string $role = 'admin'): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function chatOn(string $url = CHAT_URL): void
{
    app(Chat::class)->set($url, chatPerson());
}

it('is off by default: nothing is queued and no call is made', function () {
    Queue::fake();

    expect(app(Chat::class)->enabled())->toBeFalse()->and(app(Chat::class)->host())->toBeNull()
        ->and(app(Chat::class)->post('Hello'))->toBeFalse()
        ->and(app(Chat::class)->deliver('Hello'))->toBeFalse();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('offers the step to rules only while an address is set, and a rule without it fails instead of sending', function () {
    app(TenantModules::class)->enable('automation');
    $steps = fn (): mixed => app(Automations::class)->source('automation');
    $keys = fn (): array => array_column($steps()->actions(chatPerson(), null), 'key');
    $happened = new Happened('automation.schedule');

    expect($keys())->toBe(['automation.notify']);
    expect(fn () => $steps()->act('automation.chat', ['text' => 'Hi'], $happened, chatPerson(), false))->toThrow(ValidationException::class);

    chatOn();
    Queue::fake();
    expect($keys())->toBe(['automation.notify', 'automation.chat'])->and($steps()->outward())->toBe(['automation.chat']);
    // Not for who may not manage settings, neither offered nor taken when the rule runs as them.
    $other = chatPerson('employee');
    expect(array_column($steps()->actions($other, null), 'key'))->toBe(['automation.notify']);
    expect(fn () => $steps()->act('automation.chat', ['text' => 'Hi'], $happened, $other, false))->toThrow(ValidationException::class);
    // A trial run says what it would do and sends nothing.
    $steps()->act('automation.chat', ['text' => 'Hi'], $happened, chatPerson(), true);
    Queue::assertNothingPushed();
    $steps()->act('automation.chat', ['text' => 'Hi'], $happened, chatPerson(), false);
    Queue::assertPushed(PostChatMessage::class, 1);
    Http::assertNothingSent();
});

it('refuses addresses that are not https and public names, and keeps nothing', function (string $url) {
    expect(fn () => app(Chat::class)->set($url, chatPerson()))->toThrow(ValidationException::class);
    expect(ChatWebhook::query()->count())->toBe(0);
})->with([
    'http' => 'http://hook.example.com/in',
    'private ip' => 'https://10.0.0.5/in',
    'loopback' => 'https://127.0.0.1/in',
    'metadata' => 'https://169.254.169.254/latest',
    'ipv6' => 'https://[::1]/in',
    'no dot' => 'https://localhost/in',
    'with sign-in data' => 'https://user:pass@hook.example.com/in',
    'other protocol' => 'ftp://hook.example.com/in',
    'too long' => 'https://hook.example.com/'.str_repeat('a', 500),
]);

it('refuses a name that resolves to a private, loopback, link-local or metadata address, without any call', function (string $host) {
    chatOn("https://{$host}/in");
    Http::fake();

    expect(app(Chat::class)->deliver('Hello'))->toBeFalse();
    Http::assertNothingSent();
})->with(['internal.example.com', 'loopback.example.com', 'meta.example.com', 'six.example.com', 'unknown.example.com']);

it('posts the text as JSON to the address, and a test message is fixed', function () {
    app()->setLocale('en');
    Http::fake(['hook.example.com/*' => Http::response('ok')]);
    chatOn();

    expect(app(Chat::class)->deliver('Task done'))->toBeTrue()
        ->and(app(Chat::class)->test(chatPerson()))->toBeTrue();

    $sent = Http::recorded();
    expect($sent)->toHaveCount(2)
        ->and($sent[0][0]->url())->toBe(CHAT_URL)
        ->and($sent[0][0]->method())->toBe('POST')
        ->and($sent[0][0]->data())->toBe(['text' => 'Task done', 'content' => 'Task done'])
        ->and($sent[1][0]->data()['text'])->toContain('Test message')->not->toContain('Task done');
    expect(DB::table('audit_log')->where('action', 'chat.tested')->count())->toBe(1);
});

it('does not follow a redirect: one call, a failure in the log without the address', function () {
    Http::fake(['hook.example.com/*' => Http::response('', 302, ['Location' => 'https://internal.example.com/steal'])]);
    chatOn();
    Log::spy();

    expect(app(Chat::class)->deliver('Hello'))->toBeFalse();

    expect(Http::recorded())->toHaveCount(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['host' => 'hook.example.com', 'status' => 302]);
});

it('calls only the checked address, without redirects, and stops an answer that grows too large', function () {
    $options = app(PublicAddress::class)->client(CHAT_URL, 5)?->getOptions();

    expect($options['allow_redirects'])->toBeFalse()->and($options['curl'][CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTPS)
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['hook.example.com:443:93.184.215.14'])->and($options['timeout'])->toBe(5);
});

it('drops the answer and ends the call when it grows beyond what is read', function () {
    $body = Chat::body();

    expect($body->write(str_repeat('a', 16000)))->toBe(16000)->and($body->write(str_repeat('a', 384)))->toBe(384)
        ->and($body->write('a'))->toBe(0);
});

it('holds messages back beyond thirty in ten minutes, per company', function () {
    chatOn();
    Queue::fake();
    $sent = 0;
    foreach (range(1, 35) as $i) {
        $sent += app(Chat::class)->post("Message {$i}") ? 1 : 0;
    }

    expect($sent)->toBe(30);
    Queue::assertPushed(PostChatMessage::class, 30);
});

it('refuses an address whose host is longer than a column can keep', function () {
    $host = str_repeat('a', 60).'.'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.'.str_repeat('e', 20).'.com';
    expect(fn () => app(Chat::class)->set("https://{$host}/x", chatPerson()))->toThrow(ValidationException::class)
        ->and(ChatWebhook::query()->count())->toBe(0);
});

it('counts a refusal or an error as not delivered and never throws', function () {
    Http::fake(['hook.example.com/*' => Http::sequence()->push('no', 500)->push('no', 404)->pushFailedConnection()]);
    chatOn();

    expect(app(Chat::class)->deliver('a'))->toBeFalse()->and(app(Chat::class)->deliver('b'))->toBeFalse()->and(app(Chat::class)->deliver('c'))->toBeFalse();
});

it('keeps the address out of the queue and reads it when the job runs', function () {
    Queue::fake();
    chatOn();
    expect(app(Chat::class)->post('Hello'))->toBeTrue();

    Queue::assertPushed(PostChatMessage::class, fn (PostChatMessage $job): bool => ! str_contains(serialize($job), 'hook.example.com') && ! str_contains(serialize($job), 'not-for-the-log'));

    // The address was removed before the job ran: nothing is sent.
    Http::fake();
    app(Chat::class)->remove(chatPerson());
    (new PostChatMessage((string) app(TenantContext::class)->id(), 'Hello'))->handle(app(TenantContext::class));
    Http::assertNothingSent();
});

it('runs the job in the company that queued it, and posts only to that company address', function () {
    Http::fake(['*' => Http::response('ok')]);
    chatOn();
    $here = app(TenantContext::class)->current();
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => app(Chat::class)->set('https://other.example.com/in/secret', chatPerson()));

    // Another company's address is not ours: ours is the only one that exists here.
    expect(app(Chat::class)->host())->toBe('hook.example.com')->and(ChatWebhook::query()->count())->toBe(1);

    (new PostChatMessage($other->id, 'For the others'))->handle(app(TenantContext::class));
    (new PostChatMessage($here->id, 'For us'))->handle(app(TenantContext::class));

    $urls = array_map(fn (array $pair): string => $pair[0]->url(), Http::recorded()->all());
    expect($urls)->toBe(['https://other.example.com/in/secret', CHAT_URL])->and(app(TenantContext::class)->id())->toBe($here->id);
});

it('posts nothing for a company without an address although another has one', function () {
    Http::fake();
    $other = Tenant::factory()->create();
    app(TenantContext::class)->run($other, fn () => app(Chat::class)->set(CHAT_URL, chatPerson()));
    Queue::fake();

    expect(app(Chat::class)->enabled())->toBeFalse()->and(app(Chat::class)->post('Hello'))->toBeFalse()
        ->and(app(Chat::class)->deliver('Hello'))->toBeFalse();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('keeps the text to text only', function (string $given, string $expected) {
    expect(Chat::clean($given))->toBe($expected);
})->with([
    'plain' => ['Task P-1 is done', 'Task P-1 is done'],
    'markdown' => ['*bold* _it_ ~x~ `code` [a](https://evil.example) # head | cell', '\*bold\* \_it\_ \~x\~ \`code\` \[a\](https://evil.example) \# head \| cell'],
    'html and link syntax' => ['<b>x</b> <https://evil.example|Click> <!channel>', '&lt;b&gt;x&lt;/b&gt; &lt;https://evil.example\|Click&gt; &lt;!channel&gt;'],
    'ampersand once' => ['a & b &amp; c', 'a &amp; b &amp;amp; c'],
    'mentions' => ['@channel @here @everyone me@example.com', "@\u{200B}channel @\u{200B}here @\u{200B}everyone me@\u{200B}example.com"],
    'backslash' => ['a\\b', 'a\\\\b'],
    'control characters' => ["a\x00b\x1b[31m\u{202E}c\td\r\ne", "ab\\[31mcd\ne"],
    'broken utf-8' => ["ok\xC3\x28", 'ok?('],
    'empty' => ['  ', ''],
]);

it('cuts a long text before it is escaped', function () {
    $long = Chat::clean(str_repeat('*', 5000));

    expect(mb_strlen($long))->toBe(Chat::MAX_TEXT * 2)->and(Chat::clean(str_repeat('a', 5000)))->toHaveLength(Chat::MAX_TEXT);
});

it('lets administrators with a fresh password set, test and remove the address, and shows only the host', function () {
    Http::fake(['hook.example.com/*' => Http::response('ok')]);
    $admin = chatPerson();
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    $this->get('/admin/integrations')->assertOk()->assertInertia(fn ($page) => $page->where('chat.host', null));
    $this->post('/admin/integrations/chat/try')->assertRedirect();
    Http::assertNothingSent();

    $this->put('/admin/integrations/chat', ['url' => 'http://hook.example.com/in'])->assertSessionHasErrors('url');
    $this->put('/admin/integrations/chat', ['url' => CHAT_URL])->assertSessionHasNoErrors();

    $page = $this->get('/admin/integrations');
    $page->assertInertia(fn ($p) => $p->where('chat', ['host' => 'hook.example.com']));
    expect($page->getContent())->not->toContain('not-for-the-log');
    // Encrypted at rest, with the host beside it in the open.
    $row = DB::table('chat_webhooks')->first();
    expect($row->url)->not->toContain('hook.example.com')->not->toContain('not-for-the-log')->and($row->host)->toBe('hook.example.com')
        ->and(ChatWebhook::query()->sole()->url)->toBe(CHAT_URL);
    $entries = DB::table('audit_log')->where('action', 'chat.address_set')->get();
    expect($entries)->toHaveCount(1)->and($entries[0]->context)->toContain('hook.example.com')->not->toContain('not-for-the-log')
        ->and($entries[0]->actor_id)->toBe($admin->id);

    $this->post('/admin/integrations/chat/try')->assertRedirect();
    expect(Http::recorded())->toHaveCount(1);

    $this->delete('/admin/integrations/chat')->assertRedirect();
    expect(app(Chat::class)->enabled())->toBeFalse()->and(DB::table('audit_log')->where('action', 'chat.address_removed')->count())->toBe(1);
});

it('lets nobody else change the address, and asks the administrator for the password', function () {
    $this->actingAs(chatPerson('employee'))->withSession(['auth.password_confirmed_at' => time()]);
    $this->put('/admin/integrations/chat', ['url' => CHAT_URL])->assertForbidden();
    $this->post('/admin/integrations/chat/try')->assertForbidden();
    $this->delete('/admin/integrations/chat')->assertForbidden();

    auth()->logout();
    $this->flushSession()->actingAs(chatPerson())->put('/admin/integrations/chat', ['url' => CHAT_URL])->assertRedirect('/user/confirm-password');
    expect(ChatWebhook::query()->count())->toBe(0);
});

it('limits the test message of the screen to 30 a minute, as the REST API does', function () {
    Http::fake(['hook.example.com/*' => Http::response('ok')]);
    $this->actingAs(chatPerson())->withSession(['auth.password_confirmed_at' => time()]);

    foreach (range(1, 30) as $_) {
        $this->post('/admin/integrations/chat/try')->assertRedirect();
    }
    $this->post('/admin/integrations/chat/try')->assertTooManyRequests();
});

it('offers the same through the REST API with the admin scope and the permission', function () {
    Http::fake(['hook.example.com/*' => Http::response('ok')]);
    $admin = chatPerson();
    $secret = app(ApiTokens::class)->create($admin, 'chat', ['core:admin'], 30)['secret'];

    $this->withToken($secret)->postJson('/api/v1/connections/chat/try')->assertStatus(409);
    $this->withToken($secret)->putJson('/api/v1/connections/chat', ['url' => 'http://hook.example.com/in'])->assertUnprocessable();
    $this->withToken($secret)->putJson('/api/v1/connections/chat', ['url' => CHAT_URL])->assertOk()->assertExactJson(['host' => 'hook.example.com']);
    $this->withToken($secret)->getJson('/api/v1/connections')->assertOk()->assertJsonPath('chat', ['host' => 'hook.example.com']);
    $this->withToken($secret)->postJson('/api/v1/connections/chat/try')->assertOk()->assertExactJson(['delivered' => true]);

    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokens::class)->create($admin, 'read', ['core:read'], 30)['secret'])->deleteJson('/api/v1/connections/chat')->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken(app(ApiTokens::class)->create(chatPerson('employee'), 'chat', ['core:admin'], 30)['secret'])->deleteJson('/api/v1/connections/chat')->assertForbidden();
    expect(ChatWebhook::query()->count())->toBe(1);

    app('auth')->forgetGuards();
    $this->withToken($secret)->deleteJson('/api/v1/connections/chat')->assertOk()->assertExactJson(['deleted' => true]);
    expect(ChatWebhook::query()->count())->toBe(0);
});

it('keeps the text of a queued message encrypted in the queue', function () {
    expect(new PostChatMessage('tenant', 'text'))->toBeInstanceOf(ShouldBeEncrypted::class);
});
