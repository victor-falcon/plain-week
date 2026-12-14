<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * A browser for tests about how long a sign-in lasts. Each request carries only the cookies the browser still holds
 * (an expired one is dropped), and the app keeps nothing between requests but the database: sessions use the database
 * driver, and neither the session nor the signed-in user is kept in memory, as they are between ordinary test requests.
 */
final class Browser
{
    /** @var array<string, Cookie> */
    private array $cookies = [];

    public function __construct(private readonly TestCase $test)
    {
        self::useDatabaseSessions();
    }

    /**
     * Sessions in the database, where they expire, instead of the test suite's array driver. Call it before signing in
     * with the usual test helpers and handing the result to `after()`.
     */
    public static function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
    }

    /**
     * A browser holding the cookies `$response` set, such as the end of a sign-in made with the usual test helpers.
     */
    public static function after(TestCase $test, TestResponse $response): self
    {
        $browser = new self($test);
        $browser->keep($response);

        return $browser;
    }

    public function get(string $uri): TestResponse
    {
        return $this->send('GET', $uri);
    }

    public function getJson(string $uri): TestResponse
    {
        return $this->send('GET', $uri, server: ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function post(string $uri, array $data = []): TestResponse
    {
        return $this->send('POST', $uri, $data);
    }

    public function sessionCookie(): Cookie
    {
        return $this->cookies[config('session.cookie')] ?? throw new RuntimeException('The browser holds no session cookie.');
    }

    /** The "remember me" cookie of the web guard (`remember_web_<hash>`). */
    public function rememberCookie(): Cookie
    {
        return $this->cookies[Auth::guard('web')->getRecallerName()] ?? throw new RuntimeException('The browser holds no remember cookie.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $server
     */
    public function send(string $method, string $uri, array $data = [], array $server = []): TestResponse
    {
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');

        $now = now()->getTimestamp();
        $cookies = array_map(
            fn (Cookie $cookie) => $cookie->getValue(),
            array_filter($this->cookies, fn (Cookie $cookie) => $cookie->getExpiresTime() === 0 || $cookie->getExpiresTime() > $now),
        );

        $response = $this->test->call($method, $uri, $data, $cookies, [], $server);
        $this->keep($response);

        return $response;
    }

    private function keep(TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getValue() === null || $cookie->getValue() === '') {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $cookie;
            }
        }
    }
}
