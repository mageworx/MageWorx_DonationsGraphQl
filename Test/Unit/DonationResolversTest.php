<?php
/**
 * Copyright © MageWorx. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace MageWorx\DonationsGraphQl\Test\Unit;

use Magento\Framework\Api\DataObjectHelper;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\GraphQl\Model\Query\Context;
use Magento\GraphQl\Model\Query\ContextExtension;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\QuoteGraphQl\Model\Cart\GetCartForUser;
use Magento\Store\Model\Store;
use MageWorx\Donations\Api\Data\DonationDataInterface;
use MageWorx\Donations\Api\Data\DonationDataInterfaceFactory;
use MageWorx\Donations\Api\DonationManagementInterface;
use MageWorx\Donations\Helper\Data;
use MageWorx\Donations\Model\DonationData;
use MageWorx\DonationsGraphQl\Model\CharitiesDataProvider;
use MageWorx\DonationsGraphQl\Model\Resolver\AddDonationToCart;
use MageWorx\DonationsGraphQl\Model\Resolver\AddedDonation;
use MageWorx\DonationsGraphQl\Model\Resolver\DonationsInfo;
use PHPUnit\Framework\TestCase;

class DonationResolversTest extends TestCase
{
    public function testAddDonationOmitsNullFieldsAndKeepsExplicitZeroAndFalse(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(3);
        $extension = $this->createMock(ContextExtension::class);
        $extension->method('getStore')->willReturn($store);
        $context = $this->createMock(Context::class);
        $context->method('getUserId')->willReturn(12);
        $context->method('getExtensionAttributes')->willReturn($extension);
        $cart = $this->createMock(Quote::class);
        $cart->method('getId')->willReturn(27);
        $getCartForUser = $this->createMock(GetCartForUser::class);
        $getCartForUser->expects($this->once())->method('execute')->with('cart-mask', 12, 3)->willReturn($cart);
        $data = new DonationData();
        $factory = $this->createMock(DonationDataInterfaceFactory::class);
        $factory->method('create')->willReturn($data);
        $helper = $this->createMock(DataObjectHelper::class);
        $helper->expects($this->once())->method('populateWithArray')->with(
            $data,
            ['cart_id' => 'cart-mask', 'amount' => 0.0, 'uk_confirm' => false],
            DonationDataInterface::class
        );
        $management = $this->createMock(DonationManagementInterface::class);
        $management->expects($this->once())->method('addToCart')->with(27, $data)->willReturn(true);
        $resolver = new AddDonationToCart($getCartForUser, $management, $helper, $factory);

        $result = $resolver->resolve(
            $this->createMock(Field::class),
            $context,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => [
                'cart_id' => 'cart-mask',
                'amount' => 0.0,
                'charity_id' => null,
                'uk_confirm' => false,
                'gift_aid_address' => null,
            ]]
        );

        self::assertSame($cart, $result['cart']['model']);
    }

    public function testAddedDonationReturnsTheCollectedAmountAndItsQuoteCurrency(): void
    {
        $serializer = new Json();
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $address->setMageworxDonationDetails($serializer->serialize([
            'charity_id' => 5,
            'donation' => 8.008,
            'global_donation' => 8.008,
        ]));
        $cart = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getShippingAddress', 'getIsVirtual', 'getStore'])->getMock();
        $cart->method('getIsVirtual')->willReturn(false);
        $cart->method('getShippingAddress')->willReturn($address);
        $cart->setData('base_currency_code', 'USD')
            ->setData('quote_currency_code', 'EUR')
            ->setData('base_to_quote_rate', 1.25);
        $store = $this->createMock(Store::class);
        $cart->method('getStore')->willReturn($store);
        $price = $this->createMock(PriceCurrencyInterface::class);
        $price->expects($this->exactly(2))->method('format')->with(10.01, false, 2, $store, 'EUR')
            ->willReturn('€10.01');

        $result = (new AddedDonation($serializer, $price))->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            ['model' => $cart]
        );

        self::assertSame(['value' => 10.01, 'currency_code' => 'EUR', 'label' => '€10.01'], $result['amount']);
        self::assertSame($result['amount'], $result['global_amount']);
    }

    public function testDonationInfoUsesTheStoreCurrencyAndScopeForPresetAmounts(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $extension = $this->createMock(ContextExtension::class);
        $extension->method('getStore')->willReturn($store);
        $context = $this->createMock(Context::class);
        $context->method('getExtensionAttributes')->willReturn($extension);
        $config = $this->createMock(Data::class);
        $config->method('getMinimumDonation')->with(3)->willReturn(4.0);
        $config->method('isShowPredefinedValues')->with(3)->willReturn(true);
        $config->method('getPredefinedValuesDonation')->with(3)->willReturn([2, 4, 8]);
        $dataProvider = $this->createMock(CharitiesDataProvider::class);
        $dataProvider->expects($this->once())->method('getData')->with(3)->willReturn([]);
        $price = $this->createMock(PriceCurrencyInterface::class);
        $price->method('convertAndRound')->willReturnCallback(static fn(float $base): float => $base * 1.25);
        $price->method('format')->willReturnCallback(static fn(float $display): string => sprintf('€%.2f', $display));

        $result = (new DonationsInfo($config, $dataProvider, $price))->resolve(
            $this->createMock(Field::class),
            $context,
            $this->createMock(ResolveInfo::class)
        );

        self::assertSame(['value' => 5.0, 'currency_code' => 'EUR', 'label' => '€5.00'], $result['min_value']);
        self::assertSame([5.0, 10.0], array_column($result['predefined_values'], 'value'));
    }
}
