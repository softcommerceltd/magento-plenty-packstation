<?php
/**
 * Copyright © Soft Commerce Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace SoftCommerce\PlentyPackstation\Plugin;

use Magento\Framework\Exception\LocalizedException;
use Netresearch\ShippingCore\Model\ShippingSettings\ShippingOption\Codes;
use Netresearch\ShippingCore\Model\ShippingSettings\ShippingOption\Selection\OrderSelectionManager;
use Psr\Log\LoggerInterface;
use SoftCommerce\Core\Model\Source\StatusInterface;
use SoftCommerce\PlentyCustomerRestApi\Model\AddressInterface as HttpClient;
use SoftCommerce\PlentyOrderProfile\Model\OrderExportService\Generator\OrderAddress;

/**
 * Class OrderAddressExportGeneratorPlugin used to
 * intercept order address generation process
 * in order to provide PackStation address.
 */
class OrderAddressExportGeneratorPlugin
{
    /**#@+
     * PackStation metadata
     */
    private const POSTOFFICE = 'postoffice';
    private const SERVICEPOINT = 'servicepoint';

    /**
     * @var OrderSelectionManager
     */
    private OrderSelectionManager $orderSelectionManager;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;


    /**
     * @param OrderSelectionManager $orderSelectionManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        OrderSelectionManager $orderSelectionManager,
        LoggerInterface $logger
    ) {
        $this->orderSelectionManager = $orderSelectionManager;
        $this->logger = $logger;
    }

    /**
     * @param OrderAddress $subject
     * @param array $result
     * @return array
     * @throws LocalizedException
     */
    public function afterGenerate(OrderAddress $subject, array $result): array
    {
        $orderAddress = $subject->getSubject();
        if ($orderAddress->getAddressType() !== 'shipping') {
            return $result;
        }

        $selections = $this->orderSelectionManager->load((int) $orderAddress->getId()) ?: [];

        $addressLines = [];
        foreach ($selections as $selection) {
            if ($selection->getShippingOptionCode() !== Codes::SERVICE_OPTION_DELIVERY_LOCATION) {
                continue;
            }

            $addressLines[$selection->getInputCode()] = $selection->getInputValue();
        }

        $typeId = $addressLines['type'] ?? null;
        if (!$addressLines || !$typeId) {
            return $result;
        }

        // Store original address for logging
        $originalAddress = [
            'street' => $result[HttpClient::ADDRESS1] ?? '',
            'city' => $result[HttpClient::TOWN] ?? '',
            'postcode' => $result[HttpClient::POSTAL_CODE] ?? '',
            'customer_id' => $orderAddress->getCustomerId(),
            'order_id' => $orderAddress->getParentId()
        ];

        $commonFields = [
            HttpClient::POSTAL_CODE => $addressLines['postalCode'] ?? '',
            HttpClient::TOWN => $addressLines['city'] ?? '',
            HttpClient::STATE_ID => null
        ];

        if (isset($result[HttpClient::ADDRESS2])) {
            $result[HttpClient::ADDRESS2] = '';
        }

        if (isset($result[HttpClient::ADDRESS3])) {
            $result[HttpClient::ADDRESS3] = '';
        }

        $typeId = strtolower($typeId);
        if (in_array($typeId, [self::POSTOFFICE, self::SERVICEPOINT])) {
            $result[HttpClient::GENDER] = '';
            $result[HttpClient::TITLE] = '';
            $result[HttpClient::NAME1] = '';
            $result[HttpClient::ADDRESS1] = $addressLines['displayName'] ?? '';
        } else {
            $result[HttpClient::NAME1] = '';

            if ($postNumber = $addressLines['customerPostnumber'] ?? null) {
                $result[HttpClient::NAME4] = $postNumber;
                $result[HttpClient::ADDRESS1] = $addressLines['displayName'] ?? '';
            } else {
                $result[HttpClient::NAME1] = $addressLines['displayName'] ?? '';
            }
        }

        $finalResult = array_merge($result, $commonFields);

        // Log address transformation
        $this->logAddressTransformation($subject, $originalAddress, $finalResult, $addressLines);

        // Add validation warning if significant address change detected
        $this->validateAddressChange($subject, $originalAddress, $finalResult);

        return $finalResult;
    }

    /**
     * Log address transformation for debugging
     *
     * @param OrderAddress $subject
     * @param array $originalAddress
     * @param array $transformedAddress
     * @param array $deliveryLocationData
     * @return void
     */
    private function logAddressTransformation(
        OrderAddress $subject,
        array $originalAddress,
        array $transformedAddress,
        array $deliveryLocationData
    ): void {
        $context = [
            'order_id' => $originalAddress['order_id'] ?? 'unknown',
            'customer_id' => $originalAddress['customer_id'] ?? 'unknown',
            'original_address' => [
                'street' => $originalAddress['street'],
                'city' => $originalAddress['city'],
                'postcode' => $originalAddress['postcode']
            ],
            'transformed_address' => [
                'street' => $transformedAddress[HttpClient::ADDRESS1] ?? '',
                'city' => $transformedAddress[HttpClient::TOWN] ?? '',
                'postcode' => $transformedAddress[HttpClient::POSTAL_CODE] ?? ''
            ],
            'delivery_location_data' => $deliveryLocationData
        ];

        $this->logger->info(
            'PackStation address transformation applied',
            $context
        );
    }

    /**
     * Validate address change and add warning to message storage if needed
     *
     * @param OrderAddress $subject
     * @param array $originalAddress
     * @param array $transformedAddress
     * @return void
     * @throws LocalizedException
     */
    private function validateAddressChange(
        OrderAddress $subject,
        array $originalAddress,
        array $transformedAddress
    ): void {
        $originalCity = strtolower(trim($originalAddress['city']));
        $transformedCity = strtolower(trim($transformedAddress[HttpClient::TOWN] ?? ''));
        $originalPostcode = trim($originalAddress['postcode']);
        $transformedPostcode = trim($transformedAddress[HttpClient::POSTAL_CODE] ?? '');

        // Check if city or postcode changed significantly
        if (($originalCity && $originalCity !== $transformedCity) ||
            ($originalPostcode && $originalPostcode !== $transformedPostcode)
        ) {
            try {
                $messageStorage = $subject->getContext()->getMessageStorage();
                $processorId = $subject->getContext()->getProcessorId();

                $warningMessage = __(
                    'PackStation address override: Original address (Street: %1, City: %2, Postcode: %3) '
                    . 'was replaced with delivery location (Street: %4, City: %5, Postcode: %6). '
                    . 'Customer ID: %7',
                    $originalAddress['street'],
                    $originalAddress['city'],
                    $originalAddress['postcode'],
                    $transformedAddress[HttpClient::ADDRESS1] ?? '',
                    $transformedAddress[HttpClient::TOWN] ?? '',
                    $transformedAddress[HttpClient::POSTAL_CODE] ?? '',
                    $originalAddress['customer_id'] ?? 'unknown'
                );

                $messageStorage->addData(
                    $warningMessage,
                    $processorId,
                    StatusInterface::WARNING
                );
            } catch (\Exception $e) {
                // If we can't access message storage, at least log the warning
                $this->logger->warning(
                    'Significant address change detected during PackStation transformation',
                    [
                        'error' => $e->getMessage(),
                        'original_city' => $originalAddress['city'],
                        'transformed_city' => $transformedAddress[HttpClient::TOWN] ?? '',
                        'original_postcode' => $originalAddress['postcode'],
                        'transformed_postcode' => $transformedAddress[HttpClient::POSTAL_CODE] ?? ''
                    ]
                );
            }

            // Log as critical to trigger email notification
            $this->logCriticalAddressChange($subject, $originalAddress, $transformedAddress);
        }
    }

    /**
     * Log critical address change to trigger email notification
     *
     * @param OrderAddress $subject
     * @param array $originalAddress
     * @param array $transformedAddress
     * @return void
     * @throws LocalizedException
     */
    private function logCriticalAddressChange(
        OrderAddress $subject,
        array $originalAddress,
        array $transformedAddress
    ): void {
        $message = sprintf(
            "CRITICAL: PackStation Address Override Detected\n\n"
            . "Order ID: %s\n"
            . "Customer ID: %s\n\n"
            . "ORIGINAL CUSTOMER ADDRESS:\n"
            . "  Street: %s\n"
            . "  City: %s\n"
            . "  Postcode: %s\n\n"
            . "TRANSFORMED TO DELIVERY LOCATION:\n"
            . "  Street: %s\n"
            . "  City: %s\n"
            . "  Postcode: %s\n\n"
            . "This address transformation may indicate a configuration issue.\n"
            . "The customer's actual address has been replaced with a delivery location address.",
            $originalAddress['order_id'] ?? 'unknown',
            $originalAddress['customer_id'] ?? 'unknown',
            $originalAddress['street'],
            $originalAddress['city'],
            $originalAddress['postcode'],
            $transformedAddress[HttpClient::ADDRESS1] ?? '',
            $transformedAddress[HttpClient::TOWN] ?? '',
            $transformedAddress[HttpClient::POSTAL_CODE] ?? ''
        );

        $salesOrder = $subject->getContext()?->getSalesOrder();

        // Log as critical - this will trigger the MailStreamHandler if configured
        $this->logger->critical(
            $message,
            [
                'increment_id' => $salesOrder?->getIncrementId() ?? $subject->getContext()->getProcessorId(),
                'order_id' => $originalAddress['order_id'] ?? 'unknown',
                'customer_id' => $salesOrder?->getCustomerId() ?? ($originalAddress['customer_id'] ?? 'unknown'),
                'original_address' => $originalAddress,
                'transformed_address' => $transformedAddress
            ]
        );
    }
}
