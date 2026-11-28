<?php
/**
 * Copyright © MageWorx. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace MageWorx\DonationsGraphQl\Model\Resolver;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Quote\Model\Quote;
use MageWorx\Donations\Model\QuoteCurrency;

class AddedDonation implements ResolverInterface
{
    /**
     * @var QuoteCurrency
     */
    private $quoteCurrency;

    /**
     * @var SerializerInterface
     */
    protected $serializer;

    /**
     * @var PriceCurrencyInterface
     */
    protected $priceCurrency;

    /**
     * AddedDonation constructor.
     *
     * @param SerializerInterface $serializer
     * @param PriceCurrencyInterface $priceCurrency
     * @param QuoteCurrency|null $quoteCurrency
     */
    public function __construct(
        SerializerInterface $serializer,
        PriceCurrencyInterface $priceCurrency,
        ?QuoteCurrency $quoteCurrency = null
    ) {
        $this->serializer    = $serializer;
        $this->priceCurrency = $priceCurrency;
        $this->quoteCurrency = $quoteCurrency ?? new QuoteCurrency();
    }

    /**
     * @param Field $field
     * @param ContextInterface $context
     * @param ResolveInfo $info
     * @param array|null $value
     * @param array|null $args
     * @return array|null
     * @throws LocalizedException
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        if (!isset($value['model'])) {
            throw new LocalizedException(__('"model" value should be specified'));
        }

        $cart    = $value['model'];
        $address = $cart->getIsVirtual() ? $cart->getBillingAddress() : $cart->getShippingAddress();

        if (!$address) {
            return null;
        }

        $details = $address->getMageworxDonationDetails();

        if (empty($details)) {
            return null;
        }
        try {
            $details = $this->serializer->unserialize($details);
        } catch (\InvalidArgumentException $exception) {
            return null;
        }
        if (!is_array($details)) {
            return null;
        }
        $isUseRoundUp = isset($details['isUseDonationRoundUp']) ? (bool)$details['isUseDonationRoundUp'] : null;
        $ukAddress    = isset($details['uk_address_for_gift_aid']) ? $details['uk_address_for_gift_aid'] : null;

        return [
            'charity_id'       => isset($details['charity_id']) ? (int)$details['charity_id'] : null,
            'charity_name'     => isset($details['charity_title']) ? $details['charity_title'] : null,
            'global_amount'    => $this->getAmountData($details, 'global_donation', $cart),
            'amount'           => $this->getAmountData($details, 'donation', $cart),
            'round_up'         => $isUseRoundUp,
            'gift_aid_address' => $ukAddress
        ];
    }

    /**
     * @param array $details
     * @param string $key
     * @param Quote $cart
     * @return array|null
     */
    protected function getAmountData(array $details, string $key, Quote $cart): ?array
    {
        if (isset($details[$key])) {
            return $this->getDonationAmountData((float)$details[$key], $cart);
        }

        return null;
    }

    /**
     * @param float $value
     * @param Quote $cart
     * @return array
     */
    protected function getDonationAmountData(float $value, Quote $cart): array
    {
        $displayValue = $this->quoteCurrency->toDisplayOrZero($cart, $value);

        return [
            'value'         => $displayValue,
            'currency_code' => $cart->getQuoteCurrencyCode(),
            'label'         => $this->priceCurrency->format(
                $displayValue,
                false,
                PriceCurrencyInterface::DEFAULT_PRECISION,
                $cart->getStore(),
                $cart->getQuoteCurrencyCode()
            )
        ];
    }
}
