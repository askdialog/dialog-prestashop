<?php

namespace Dialog\AskDialog\Tests\Unit\Service\Export;

use Dialog\AskDialog\Service\Export\CmsExportService;
use PHPUnit\Framework\TestCase;

class CmsExportServiceTest extends TestCase
{
    public function testKeepsTheLanguagePrefixOfAFriendlyUrl()
    {
        $this->assertSame('fr/content/4-about-us', CmsExportService::urlPath('https://shop.example/fr/content/4-about-us'));
    }

    public function testKeepsTheQueryThatCarriesThePageWithoutFriendlyUrls()
    {
        $this->assertSame(
            'index.php?id_cms=4&controller=cms&id_lang=1',
            CmsExportService::urlPath('http://shop.example:8080/index.php?id_cms=4&controller=cms&id_lang=1')
        );
    }

    public function testKeepsTheFolderTheShopIsInstalledIn()
    {
        $this->assertSame('boutique/content/4-about-us', CmsExportService::urlPath('https://shop.example/boutique/content/4-about-us'));
    }
}
