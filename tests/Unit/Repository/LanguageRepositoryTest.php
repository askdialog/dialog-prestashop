<?php

namespace Dialog\AskDialog\Tests\Unit\Repository;

use Dialog\AskDialog\Repository\LanguageRepository;
use PHPUnit\Framework\TestCase;

class LanguageRepositoryTest extends TestCase
{
    public function testLocaleFallsBackToTheNextCodeTheLanguageHas(): void
    {
        $lang = ['locale' => 'en-GB', 'language_code' => 'en-gb', 'iso_code' => 'gb'];

        $this->assertSame('en-GB', LanguageRepository::localeOf($lang));
        $this->assertSame('en-gb', LanguageRepository::localeOf(['locale' => ''] + $lang));
        $this->assertSame('gb', LanguageRepository::localeOf(['locale' => null, 'language_code' => ''] + $lang));
    }
}
