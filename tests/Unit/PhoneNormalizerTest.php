<?php

namespace Tests\Unit;

use App\Services\GreenApi\PhoneNormalizer;
use Tests\TestCase;

class PhoneNormalizerTest extends TestCase
{
    public function test_normalizes_international_and_local_numbers(): void
    {
        $this->assertSame('8801712345678', PhoneNormalizer::normalize('+880 1712-345678'));
        $this->assertSame('8801712345678', PhoneNormalizer::normalize('008801712345678'));
        $this->assertSame('8801712345678', PhoneNormalizer::normalize('01712345678', '880'));
        $this->assertSame('14155552671', PhoneNormalizer::normalize('415-555-2671', '1'));
        $this->assertNull(PhoneNormalizer::normalize('123'));
        $this->assertNull(PhoneNormalizer::normalize(''));
    }

    public function test_converts_to_and_from_green_api_chat_id(): void
    {
        $this->assertSame('8801712345678@c.us', PhoneNormalizer::toChatId('+8801712345678'));
        $this->assertSame('8801712345678@c.us', PhoneNormalizer::toChatId('8801712345678@c.us'));
        $this->assertSame('120363044555666777@g.us', PhoneNormalizer::toChatId('120363044555666777@g.us'));
        $this->assertSame('1234567890@lid', PhoneNormalizer::toChatId('1234567890@lid'));
        $this->assertSame('+8801712345678', PhoneNormalizer::chatIdToDisplay('8801712345678@c.us'));
    }
}
