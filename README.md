# Hikashop Chimpstore Plugin

Synchronize HikaShop customers and orders with a Mailchimp E-commerce Store, allowing purchases made through your Joomla website to be recorded in Mailchimp.

## Features

- Automatic customer synchronization with Mailchimp when a HikaShop order is created.
- Automatic creation or updating of Mailchimp customer records.
- Synchronization of customer email addresses, first names, and last names.
- Automatic order synchronization, including order ID, customer ID, currency, order total, and product line items.
- Support for product IDs, variant IDs, quantities, and prices.
- Optional Mailchimp campaign attribution using the `mc_cid` URL parameter or cookie.
- Customer marketing opt-in status is explicitly set to `false` when creating a new Mailchimp e-commerce customer.
- Debug logging through HikaShop's logging system.
- Detailed Mailchimp API error reporting, including field-specific validation errors.
- Configurable Mailchimp API key and E-commerce Store ID.

## Requirements

- Joomla 5.x or later
- HikaShop
- PHP 8.1.0 or later
- Mailchimp API key

## Installation

1. Download the `plg_hikashop_chimpstore.zip` file.
2. In Joomla, navigate to **System → Extensions → Install**.
3. Enable **HikaShop - Mailchimp E-commerce Integration**.
4. Open the plugin settings.
5. Enter your Mailchimp API key and E-commerce Store ID.
6. Enable Debug logging if you want to inspect synchronization activity.

## Privacy and marketing consent

Customer synchronization is intended for e-commerce recordkeeping. The `opt_in_status` value of `false` indicates that the customer has not opted in to marketing emails through this integration. Synchronizing an order does not constitute consent to receive marketing communications. Newsletter subscriptions and marketing consent should be managed separately through an appropriate subscription workflow.
