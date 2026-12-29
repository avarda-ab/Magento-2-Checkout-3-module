<?php
/**
 * @copyright Copyright © Avarda. All rights reserved.
 * @package   Avarda_Checkout3
 */
declare(strict_types=1);

namespace Avarda\Checkout3\Test\Unit\Gateway\Request;

use Avarda\Checkout3\Gateway\Request\B2cDataBuilder;
use Avarda\Checkout3\Model\Data\AddressBuilder;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class B2cDataBuilderTest extends TestCase
{
    protected B2cDataBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new B2cDataBuilder(
            $this->createMock(Session::class),
            $this->createMock(ScopeConfigInterface::class),
            new AddressBuilder(),
        );
    }

    /**
     * @dataProvider maskedValueProvider
     */
    #[DataProvider('maskedValueProvider')]
    public function testMaskedAddressIsReplacedWithEmptyAddress(string $maskedValue): void
    {
        $result = $this->builder->checkAddressData([
            B2cDataBuilder::FIRST_NAME => $maskedValue,
            B2cDataBuilder::LAST_NAME => 'Virtanen',
            B2cDataBuilder::STREET_1 => 'Katu 1',
            B2cDataBuilder::COUNTRY => 'FI',
        ]);

        $this->assertSame($this->builder->emptyAddress('FI'), $result);
    }

    public static function maskedValueProvider(): array
    {
        return [
            'asterisk' => ['M****'],
            'bullet' => ['•••••'],
            'bullet inside value' => ['Ma••i'],
        ];
    }

    public function testUnmaskedAddressIsKept(): void
    {
        $address = [
            B2cDataBuilder::FIRST_NAME => 'Matti',
            B2cDataBuilder::STREET_1 => 'Katu 1',
            B2cDataBuilder::STREET_2 => null,
            B2cDataBuilder::COUNTRY => 'FI',
        ];

        $this->assertSame($address, $this->builder->checkAddressData($address));
    }
}
