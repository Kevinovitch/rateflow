<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiDocumentationTest extends WebTestCase
{
    public function testApiEntrypointRespondsSuccessfully(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api');

        self::assertResponseStatusCodeSame(200);
    }
}
