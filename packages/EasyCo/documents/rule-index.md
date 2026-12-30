# Where is the rule for …?

One line per question: the door to call, and the test that pins it. The reasons and the limits are in [validation-architecture.md](validation-architecture.md) (§3 the owners, §6 the tests); a module developer starts with [module-guide.md](module-guide.md), «Before you write a rule».

If a door exists for a value or a decision, call it. Do not write the check again. A new door gets its line here in the same change; `RuleIndexTest` fails until it does.

Names are short class names; where two classes share a name the full name is written. `Class::member` is a method or a constant of that class.

## Values & input

| Question | The door | Pinned by |
|---|---|---|
| A phone number's identity key | `PhoneKeys::for`, `PhoneNumbers::parse` | `PhoneNumberDoorTest`, `PhoneKeyTest` |
| A national phone number that needs a country | `ValidPhone::NEEDS_COUNTRY` | `PhoneNumberDoorTest`, `FieldKindsTest` |
| An email address | `EmailAddress::from`, `EmailAddress::normalise` | `EmailAddressDoorTest` |
| A postcode | `PostalCodes::parse`, `ValidPostalCode` | `PostalCodeDoorTest` |
| A quantity in the cart, and its cap | `Quantities::parse`, `Quantities::CART_LINE_MAX`, `ValidQuantity` | `QuantityDoorTest` |
| The form of a promotion code | `PromotionCode::normalise` | `PromotionCodeNormalFormTest` |
| A note or a reason staff type: its length | `StaffText::note`, `StaffText::reason` | `StaffTextDoorTest` |
| A courier tracking number | `TrackingNumber::isValid`, `TrackingNumber::normalise` | `TrackingNumberRuleTest` |
| A password: its strength | `PasswordPolicy`, `PasswordRule` | `PasswordFieldsUsePolicyTest` |
| The type and the stored name of an uploaded file | `UploadedFileType` | `UploadedFileDoorTest` |

## Selling & visibility

| Question | The door | Pinned by |
|---|---|---|
| Can this variation be sold | `SellabilityPolicy::allows` | `SellabilityDoorTest` |
| May this product be listed; does its page open | `StorefrontVisibility::listed`, `StorefrontVisibility::reachable` | `ListedReachableDoorTest` |

## Money & percent

| Question | The door | Pinned by |
|---|---|---|
| A percent of money; a rounding | `Rounding::percentOf`, `BasisPoints::parse` | `RoundingDoorTest` |
| A price as text | `PriceDisplayFormatter::format`, `PriceDisplayFormatter::withCode` | `MoneyDisplayDoorTest` |

## Dates & time

| Question | The door | Pinned by |
|---|---|---|
| «Now» | `now()` in `app/`; a parameter in a package | `ClockDoorTest` |
| A date and time typed by a person, or shown to one | `StoreDateTime::parse`, `StoreDateTime::toStoreText` | `StoreDateTimeParsingTest` |
| A date-time picker in the admin | `StoreDateTime::pickerTimezone` | `StorePickerTimezoneTest` |

## Writes

| Question | The door | Pinned by |
|---|---|---|
| A change to an order (tracking number, owner of a guest order, manual shipping price) | `EasyCo\Order\Order::recordTracking`, `EasyCo\Order\Order::attachToAccount`, `EasyCo\Order\Order::markShippingPriceManual` | `OrderSaveCallersTest`, `TrackingSurvivesOrderSavesTest` |
| The tracking number on an order | `OrderTrackingRecorder::record` | `TrackingNumberRuleTest` |
| A stock quantity | `StockAdjuster::set`, `StockAdjuster::setIfUnchanged`, `StockLevelRepository` | `StockWriteCallersTest` |
| A staff member or a role | `StaffAdministration` | `StaffWriteDoorTest` |
| A customer account | `AccountRepository` | `AccountWriteDoorTest` |
| A write to a package's table | the package's own `Persistence/` repository | `RawTableWriteTest` |
| A transaction that needs gap locks | `RepeatableRead::transaction` | `RepeatableReadCallersTest` |
| What a package may depend on | the pinned pairs and the package's `composer.json` | `PackageBoundaryTest` |
| May staff use a built-in admin action | `AuthorizesViaStaffPermission` | `BuiltInActionsAreAuthorizedTest` |
| May staff change or delete a picture | `MediaRights` | `MediaRightsTest`, `MediaRightsMapTest` |
| What the core accepts of a filter listener's answer | `HookReturnGuards` | `HookReturnGuardsTest` |
| Where a mail is sent from | `MailDispatcher` | `MailLogSendDoorTest` |
| A mail provider's address | `MailTransport` | `MailProviderDoorTest` |
| Failed sign-ins | `LoginLockout` | `AccountLockoutCounterTest` |
| The address a link or a redirect carries | `UrlScheme` | `ForwardedHostTest` |

## Couriers

| Question | The door | Pinned by |
|---|---|---|
| A courier code | `CourierDirectory::canonicalCode`, `CourierDirectory::BOXNOW`, `CourierDirectory::ECONT`, `CourierDirectory::SPEEDY` | `CourierCodeLiteralTest` |
| May a new waybill be created | `WaybillRules::newWaybillCourier` | `WaybillRulesDoorTest` |
| What may be done with an existing waybill | `WaybillRules::unavailableReason` | `WaybillRulesDoorTest` |
| May a number be typed over a live waybill | `WaybillRules::manualNumberLocked` | `WaybillRulesDoorTest` |
| The shape of a courier map's message | `CourierDirectory::mapShapes` | `CourierCheckoutMapTest` |
| A waybill built from a module's draft | `ShipmentDraftVerifier::verify` | `ShipmentDraftVerifierTest` |
| The amount to collect on delivery | `CollectOnDelivery::minor` | `ModuleBoundaryDoorsTest` |
| The rows behind the amount to collect | `CollectOnDeliveryRows::forOrder` | `CollectOnDeliveryRowsDoorTest` |
| Which of an order's payment rows is the current, settled, newest or open one | `OrderPayments::current`, `OrderPayments::settled`, `OrderPayments::newest`, `OrderPayments::named`, `OrderPayments::open` | `OrderPaymentsDoorTest` |
| What the customer is shown as still to pay | `AmountDue::of` | `OrderPaymentsDoorTest` |
| How a payment method's money arrives (on delivery, a recorded bank transfer, only its provider) | `PaymentMethodRules::collectedOnDelivery`, `PaymentMethodRules::recordsBankReceipts`, `PaymentMethodRules::settledByProviderOnly` | `PaymentMethodRulesDoorTest`, `PaymentMethodLiteralTest` |
| Record that a provider holds the money of an online payment | `ProviderPaymentRecorder::record` | `ProviderPaymentDoorTest` |
| When was a payment paid | `Payment::settledAt` | `PaymentCaptureTest` |

## Text & encoding

| Question | The door | Pinned by |
|---|---|---|
| The encoding of a source file | `UTF-8 only` | `SourceEncodingTest` |

## Modules

| Question | The door | Pinned by |
|---|---|---|
| A module's own settings | `ModuleSettings` | `ModuleSettingsFenceTest` |
| A module's page: who may open it | `ModulePageGate` | `ModulePageGateTest` |
| A module's refusal naming a field | `ShipmentRefusedException::forField` | `ModulePanelFieldRefusalTest` |
| A default value in a module's panel | `CarrierRegistration::panelDefaultsKey` | `ModulePanelFieldRefusalTest` |
| The markup a module's panel may print | `ModulePanelSanitizer::CLASSES` | `ModulePanelOutputTest`, `ModulePanelKitTest` |
| Two modules for one courier | `ModulePoints::provide` | `ModulePointClaimTest` |
| Checking a module before release | `CoreUseScanner` | `CheckModuleCommandTest`, `CoreUseScannerTest` |
| Where a rule lives (this page) | `rule-index.md` | `RuleIndexTest` |
