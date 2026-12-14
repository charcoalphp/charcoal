<?php

namespace Charcoal\Tests\App\Console\Style;

use Charcoal\App\Console\Style\Header;
use Charcoal\Tests\AbstractTestCase;

/**
 * @coversDefaultClass \Charcoal\App\Console\Style\Header
 */
class HeaderTest extends AbstractTestCase
{
    public function testRendersFlameWithUnicode()
    {
        $header = Header::render('5.1.0', 'Demo', true);
        $lines  = explode("\n", $header);

        $this->assertCount(7, $lines);
        $this->assertStringContainsString('⣿⣿⣿', $header);
        $this->assertStringContainsString('<flame>Charcoal</> 5.1.0', $lines[2]);
        $this->assertStringContainsString('PHP ' . PHP_VERSION . ' · Demo', $lines[3]);
        $this->assertStringContainsString(Header::BYLINE . '</> 🚂', $lines[4]);
    }

    public function testRendersTextOnlyWithoutUnicode()
    {
        $header = Header::render('5.1.0', null, false);

        $this->assertSame(
            "<flame>Charcoal</> 5.1.0\n<muted>PHP " . PHP_VERSION . "</>\n<muted>" . Header::BYLINE . '</>',
            $header
        );
    }
}
