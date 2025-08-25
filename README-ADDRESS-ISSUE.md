# PackStation Address Transformation Issue

## Problem Description

Customer orders are being exported to PlentyMarkets with incorrect addresses when a delivery location (PackStation, Post Office, etc.) is selected. The plugin replaces the customer's actual address with the delivery location address, causing confusion.

### Example Case

**Customer's Actual Address:**
- Street: Ludwig-Lang-Str. 31-33 Postnummer 952344546
- City: Heidenheim an der Brenz
- Postcode: 89522

**Exported Address (Incorrect):**
- Street: Postfiliale 582
- City: Höxter
- Postcode: 37671

## Root Cause

The `OrderAddressExportGeneratorPlugin` unconditionally overwrites the customer's address fields with delivery location data when a SERVICE_OPTION_DELIVERY_LOCATION is detected. This happens in lines 92-96 where `$commonFields` are merged with the result, overwriting the original address.

## Solution Implemented

1. **Enhanced Logging**: Added comprehensive logging to track all address transformations
2. **Validation**: Added validation to detect significant address changes (different city/postcode)
3. **Warning Messages**: Added warnings to the message storage when addresses are overridden
4. **Dedicated Log File**: Created a dedicated log file at `/var/log/plenty_packstation.log`
5. **Email Alerts**: Added critical email alerts when address transformations are detected

## Email Alert System

The module now includes an email alert system that sends notifications when critical address changes are detected:

### How It Works

1. The plugin uses a logger configured with two handlers:
   - **File Handler**: Logs all messages to `/var/log/plenty_packstation.log`
   - **Mail Handler**: Sends emails for CRITICAL level messages only

2. When a significant address change is detected (different city or postcode), the plugin:
   - Logs a WARNING to the message storage
   - Logs a CRITICAL message to the logger, which triggers the email

3. The email is sent using the existing SoftCommerce Core email infrastructure

### Configuration

Email alerts use the core MailStreamHandler configuration in: **Stores > Configuration > Soft Commerce > Developer > Email Logs**

### Email Configuration Path
- Enable/Disable: `softcommerce_core/dev/is_active_mail_log`
- Recipient Email: `softcommerce_core/dev/mail_log_email`
- Email Identity: `softcommerce_core/dev/mail_log_email_identity`
- Email Template: `softcommerce_core/dev/mail_log_email_template` (uses existing template)

### Email Alert Contents
The email includes:
- Order ID and Customer ID
- Original customer address (street, city, postcode)
- Transformed delivery location address
- Full context data for debugging
- Timestamp of the event

## How to Monitor

1. **Check Logs**: Monitor `/var/log/plenty_packstation.log` for all address transformations
2. **Order Export Messages**: Check order export messages for warnings about address overrides
3. **Email Alerts**: Monitor the configured email inbox for critical address change notifications
4. **Validation**: The plugin now validates if the city or postcode is being significantly changed

## Configuration Changes

Updated `etc/di.xml` to:
- Inject a dedicated logger for the PackStation module
- Configure logging to a separate file for easier debugging
- Add MailStreamHandler for critical email alerts

Updated `etc/adminhtml/system.xml` to:
- Add email alert configuration options (future enhancement)

## Future Improvements

Consider:
1. Making address override configurable (enable/disable)
2. Preserving original address in a separate field
3. Adding configuration for trusted delivery locations
4. Implementing address validation against known pickup points
5. Adding whitelist functionality for known valid delivery locations