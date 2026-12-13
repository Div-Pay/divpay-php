<?php

declare(strict_types=1);

namespace DivPay\Tests;

use DivPay\DivPayClient;
use DivPay\DivPayError;
use DivPay\Http\HttpRequest;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClientOptionsTest extends TestCase
{
    private const SECRET_KEY = 'sk_test_PLACEHOLDER_SECRET_VALUE';
    private const ACCESS_TOKEN = 'token-one';

    // --- the base URL must be https -------------------------------------

    /** @return array<string, array{string}> */
    public static function insecureBaseUrls(): array
    {
        return [
            'live over http' => ['http://pay.div-pay.com/api/v1'],
            'the API over http' => ['http://pay.div-pay.com/api/v1'],
            'a LAN address' => ['http://192.168.1.10:8080/api/v1'],
            'a host that merely starts with localhost' => ['http://localhost.attacker.example/api/v1'],
            'a host that merely starts with 127.0.0.1' => ['http://127.0.0.1.attacker.example/api/v1'],
            'an upper-case scheme' => ['HTTP://PAY.DIV-PAY.COM/api/v1'],
            'ftp' => ['ftp://pay.div-pay.com/api/v1'],
        ];
    }

    #[DataProvider('insecureBaseUrls')]
    public function testTheConstructorRefusesABaseUrlThatIsNotHttps(string $baseUrl): void
    {
        try {
            $this->client(new FakeTransport(), $baseUrl);
            self::fail('Expected a DivPayError for ' . $baseUrl);
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('invalid_base_url', $error->apiCode);
        }
    }

    /** @return array<string, array{string}> */
    public static function unusableBaseUrls(): array
    {
        return [
            'no scheme' => ['pay.div-pay.com/api/v1'],
            'scheme-relative' => ['//pay.div-pay.com/api/v1'],
            'not a URL' => ['not a url at all'],
            'a file path' => ['file:///etc/passwd'],
            'a scheme with no host' => ['https:///api/v1'],
        ];
    }

    #[DataProvider('unusableBaseUrls')]
    public function testTheConstructorRefusesABaseUrlItCannotUse(string $baseUrl): void
    {
        try {
            $this->client(new FakeTransport(), $baseUrl);
            self::fail('Expected a DivPayError for ' . $baseUrl);
        } catch (DivPayError $error) {
            self::assertSame('invalid_base_url', $error->apiCode);
        }
    }

    /** @return array<string, array{string}> */
    public static function acceptableBaseUrls(): array
    {
        return [
            'live' => ['https://pay.div-pay.com/api/v1'],
            'the API with a trailing slash' => ['https://pay.div-pay.com/api/v1/'],
            'localhost over http' => ['http://localhost:3000/api/v1'],
            'LOCALHOST over http' => ['http://LOCALHOST:3000/api/v1'],
            '127.0.0.1 over http' => ['http://127.0.0.1:3000/api/v1'],
            '[::1] over http' => ['http://[::1]:3000/api/v1'],
            'localhost over https' => ['https://localhost:3000/api/v1'],
        ];
    }

    #[DataProvider('acceptableBaseUrls')]
    public function testHttpsIsAcceptedAndHttpOnlyOnALocalAddress(string $baseUrl): void
    {
        self::assertInstanceOf(DivPayClient::class, $this->client(new FakeTransport(), $baseUrl));
    }

    public function testAnEmptyBaseUrlIsStillRefusedAsAMissingOption(): void
    {
        $this->expectException(DivPayError::class);
        $this->expectExceptionMessageMatches('/baseUrl is required/');
        $this->client(new FakeTransport(), '   ');
    }

    public function testALocalHttpBaseUrlIsUsedAsGiven(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = $this->client($transport, 'http://localhost:3000/api/v1/');

        $client->createCheckout($this->checkoutParams());

        self::assertSame('http://localhost:3000/api/v1/auth/token', $transport->call(0)->url);
        self::assertSame('http://localhost:3000/api/v1/payment-links', $transport->call(1)->url);
    }

    // --- no CR or LF into a header --------------------------------------

    /** @return array<string, array{string}> */
    public static function merchantIdsWithNewlines(): array
    {
        return [
            'a line feed' => ["dp_mer_X\nX-Injected: yes"],
            'a carriage return' => ["dp_mer_X\rX-Injected: yes"],
            'CRLF and a second header' => ["dp_mer_X\r\nAuthorization: Bearer stolen"],
            'a trailing line feed' => ["dp_mer_X\n"],
        ];
    }

    #[DataProvider('merchantIdsWithNewlines')]
    public function testTheConstructorRefusesANewlineInTheMerchantId(string $merchantId): void
    {
        try {
            new DivPayClient(
                baseUrl: self::BASE_URL,
                merchantId: $merchantId,
                apiKey: self::API_KEY,
                transport: new FakeTransport(),
            );
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('invalid_options', $error->apiCode);
            self::assertMatchesRegularExpression('/carriage return or a line feed/', $error->getMessage());
        }
    }

    public function testTheConstructorRefusesANewlineInTheBaseUrl(): void
    {
        try {
            $this->client(new FakeTransport(), "https://divpay.example.test/api/v1\r\nX-Injected: yes");
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame('invalid_options', $error->apiCode);
        }
    }

    /** @return array<string, array{array<string, string>}> */
    public static function headersWithNewlines(): array
    {
        return [
            'a value with an LF' => [['merchant-id' => "dp_mer_X\nX-Injected: yes"]],
            'a value with a CR' => [['Authorization' => "Bearer t\rX-Injected: yes"]],
            'a name with a CRLF' => [["X-Thing\r\nX-Injected" => 'yes']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('headersWithNewlines')]
    public function testAnHttpRequestRefusesANewlineInAHeaderBeforeCurlSeesIt(array $headers): void
    {
        try {
            new HttpRequest(
                method: 'POST',
                url: self::BASE_URL . '/payment-links',
                headers: $headers,
                body: '{}',
            );
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('invalid_header', $error->apiCode);
        }
    }

    public function testAnHttpRequestWithOrdinaryHeadersIsBuiltAsBefore(): void
    {
        $request = new HttpRequest(
            method: 'POST',
            url: self::BASE_URL . '/payment-links',
            headers: ['merchant-id' => self::MERCHANT_ID, 'Accept' => 'application/json'],
            body: '{}',
        );

        self::assertSame(
            ['merchant-id: ' . self::MERCHANT_ID, 'Accept: application/json'],
            $request->headerLines(),
        );
    }

    // --- the key and the token do not print -----------------------------

    public function testVarDumpShowsNoSecret(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(3600, self::ACCESS_TOKEN),
            FakeTransport::linkReply(),
        ]);
        $client = new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::SECRET_KEY,
            transport: $transport,
        );

        $dump = static function (DivPayClient $client): string {
            ob_start();
            var_dump($client);

            return (string) ob_get_clean();
        };

        // Once with no token yet, once with a token cached.
        $views = [$dump($client), var_export($client->__debugInfo(), true)];
        $client->createCheckout($this->checkoutParams());
        $views[] = $dump($client);
        $views[] = var_export($client->__debugInfo(), true);

        foreach ($views as $view) {
            self::assertStringNotContainsString(self::SECRET_KEY, $view);
            self::assertStringNotContainsString(self::ACCESS_TOKEN, $view);
            self::assertStringContainsString('[redacted]', $view);
        }
    }

    public function testTheRedactedViewKeepsTheAddressingWhichIsNotSecret(): void
    {
        $client = new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::SECRET_KEY,
            timeout: 12.5,
            transport: new FakeTransport(),
        );

        self::assertSame([
            'baseUrl' => self::BASE_URL,
            'merchantId' => self::MERCHANT_ID,
            'timeout' => 12.5,
            'apiKey' => '[redacted]',
            'accessToken' => null,
        ], $client->__debugInfo());
    }

    public function testTheCachedTokenShowsOnlyAsRedactedOnceItExists(): void
    {
        $transport = new FakeTransport([
            FakeTransport::tokenReply(3600, self::ACCESS_TOKEN),
            FakeTransport::linkReply(),
        ]);
        $client = $this->client($transport);

        $client->createCheckout($this->checkoutParams());

        self::assertSame('[redacted]', $client->__debugInfo()['accessToken']);
        $client->clearToken();
        self::assertNull($client->__debugInfo()['accessToken']);
    }

    public function testAClientCannotBeSerialized(): void
    {
        $client = new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::SECRET_KEY,
            transport: new FakeTransport(),
        );

        try {
            serialize($client);
            self::fail('Expected a DivPayError');
        } catch (DivPayError $error) {
            self::assertSame('not_serializable', $error->apiCode);
        }
    }

    public function testAClientCannotBeUnserialized(): void
    {
        try {
            /** @var mixed $revived */
            $revived = @unserialize('O:19:"DivPay\\DivPayClient":0:{}');
            self::assertNotInstanceOf(
                DivPayClient::class,
                $revived,
                'A client must not come back out of unserialize()',
            );
        } catch (DivPayError $error) {
            self::assertSame('not_serializable', $error->apiCode);
        }
    }

    public function testTheKeyIsStillTheOneSentToDivPay(): void
    {
        $transport = new FakeTransport([FakeTransport::tokenReply(), FakeTransport::linkReply()]);
        $client = new DivPayClient(
            baseUrl: self::BASE_URL,
            merchantId: self::MERCHANT_ID,
            apiKey: self::SECRET_KEY,
            transport: $transport,
        );

        $client->createCheckout($this->checkoutParams());

        self::assertSame(
            ['grant_type' => 'api_key', 'api_key' => self::SECRET_KEY],
            $transport->bodyOf(0),
        );
    }
}
