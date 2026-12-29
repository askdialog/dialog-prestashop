<?php

namespace Dialog\AskDialog\Tests\Unit\Service\ShopConfiguration;

use Dialog\AskDialog\Service\ShopConfiguration\ShopRootUrl;
use PHPUnit\Framework\TestCase;

class ShopRootUrlTest extends TestCase
{
    private const SHOP = ['domain' => 'shop.example', 'domain_ssl' => 'secure.shop.example', 'uri' => '/'];

    /**
     * @dataProvider roots
     */
    public function testBuildsTheRootOfTheDefaultLanguage(?string $expected, array $shop, bool $ssl, bool $friendlyUrls, array $languages, ?string $default)
    {
        $this->assertSame($expected, ShopRootUrl::build($shop + self::SHOP, $ssl, $friendlyUrls, $languages, $default));
    }

    public static function roots(): array
    {
        return [
            'several languages' => ['https://secure.shop.example/fr/', [], true, true, ['fr', 'nl'], 'fr'],
            'a single language has no root' => ['https://secure.shop.example/', [], true, true, ['fr'], 'fr'],
            'no friendly URLs, no root' => ['https://secure.shop.example/', [], true, false, ['fr', 'nl'], 'fr'],
            'a default language the shop does not serve' => ['https://secure.shop.example/', [], true, true, ['fr', 'nl'], 'de'],
            'no default language' => ['https://secure.shop.example/', [], true, true, ['fr', 'nl'], null],
            'without SSL' => ['http://shop.example/fr/', [], false, true, ['fr', 'nl'], 'fr'],
            'a shop in a folder' => ['https://secure.shop.example/b2b/fr/', ['uri' => '/b2b/'], true, true, ['fr', 'nl'], 'fr'],
            'no address' => [null, ['domain' => null, 'domain_ssl' => null, 'uri' => ''], true, true, ['fr', 'nl'], 'fr'],
        ];
    }
}
