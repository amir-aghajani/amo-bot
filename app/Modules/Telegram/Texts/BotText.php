<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

/**
 * Every text the bot sends a customer that the admin may reword («متن‌های ربات»). The value is stored (settings key
 * `bot.text.<value>`), so it never changes. What each text is, its default and its variables are TextCatalog's.
 */
enum BotText: string
{
    // general
    case Welcome = 'welcome';
    case WelcomeNameless = 'welcome_nameless';
    case MenuPrompt = 'menu_prompt';
    case Unknown = 'unknown';
    case Error = 'error';
    case Crossed = 'crossed';
    case Banned = 'banned';
    case BotOff = 'bot_off';
    case Tutorial = 'tutorial';
    // «📚 آموزش»: a device's apps, a button tapped since its device or app went, and an app's guide on its way
    case TutorialPlatform = 'tutorial_platform';
    case TutorialGone = 'tutorial_gone';
    case TutorialSending = 'tutorial_sending';
    case Cancel = 'cancel';
    case Back = 'back';
    // «📱 اپلیکیشن فروشگاه» from a reply keyboard: the button that opens the shop's mini app
    case AppScreen = 'app_screen';
    case AppButton = 'app_button';
    case AppUnavailable = 'app_unavailable';
    // /terms: the shop's terms, which a payment in Telegram Stars names
    case Terms = 'terms';

    // gates: the phone number, the required channels
    case PhonePrompt = 'phone_prompt';
    case PhoneNeeded = 'phone_needed';
    case PhoneButton = 'phone_button';
    case PhoneNotYours = 'phone_not_yours';
    case PhoneNotIranian = 'phone_not_iranian';
    case PhoneVerified = 'phone_verified';
    case PhoneNotNeeded = 'phone_not_needed';
    case JoinPrompt = 'join_prompt';
    case JoinButton = 'join_button';
    case JoinChannel = 'join_channel';
    case JoinStillMissing = 'join_still_missing';
    case JoinDone = 'join_done';

    // shop
    case CategoriesTitle = 'categories_title';
    case CategoryOther = 'category_other';
    case CategoryEmpty = 'category_empty';
    case PlansTitle = 'plans_title';
    case PlansEmpty = 'plans_empty';
    // An agent's shop whose selling the main shop suspended: purchases, renewals, extras and tests refused (agents' bots only)
    case SellingPaused = 'selling_paused';
    case CategoryPlans = 'category_plans';
    case PlanButton = 'plan_button';
    // «🛠 ساخت سرویس دلخواه»: a service the customer builds (the main bot only)
    case CustomButton = 'custom_button';
    case CustomTraffic = 'custom_traffic';
    case CustomTrafficButton = 'custom_traffic_button';
    case CustomDays = 'custom_days';
    case CustomDaysButton = 'custom_days_button';
    case CustomTier = 'custom_tier';
    case CustomServer = 'custom_server';
    case CustomCheckout = 'custom_checkout';
    case CustomTrafficInvalid = 'custom_traffic_invalid';
    case CustomDaysInvalid = 'custom_days_invalid';
    case CustomUnavailable = 'custom_unavailable';
    case CustomPlanName = 'custom_plan_name';
    // … and a service without a plan renewed with one it builds
    case CustomRenewButton = 'custom_renew_button';
    case CustomRenewTraffic = 'custom_renew_traffic';
    case CustomRenewDays = 'custom_renew_days';
    case PlanDetails = 'plan_details';
    case PlanFirstPurchase = 'plan_first_purchase';
    case PlanAgentPrice = 'plan_agent_price';
    case PlanSale = 'plan_sale';
    case PlanPersonalDiscount = 'plan_personal_discount';
    case PlanTierDiscount = 'plan_tier_discount';
    case PlanPickServer = 'plan_pick_server';
    // «هدیه همراه خرید»: the mark on the button of a plan that brings gifts, and what they are under its details
    case GiftMark = 'gift_mark';
    case PlanGifts = 'plan_gifts';
    case PlanGiftsSomeServers = 'plan_gifts_some_servers';
    case GiftOffer = 'gift_offer';
    case GiftChoice = 'gift_choice';
    case GiftBox = 'gift_box';
    case GiftFirstPurchase = 'gift_first_purchase';
    case GiftUntil = 'gift_until';
    case GiftsMore = 'gifts_more';
    // «پرداخت به ازای مصرف»: a usage plan's button, its details, and what its creation fee reads as when it has none
    case PlanUsageButton = 'plan_usage_button';
    case PlanUsageDetails = 'plan_usage_details';
    case PlanUsageNoFee = 'plan_usage_no_fee';
    case PlanUsageFeeOnly = 'plan_usage_fee_only';
    // … and why it is not bought now: the wallet in debt, or a usage service of the customer's off for the wallet
    case PlanUsageInDebt = 'plan_usage_in_debt';
    case PlanUsageServiceOff = 'plan_usage_service_off';
    case ServerButton = 'server_button';
    case PlanNoServer = 'plan_no_server';
    case PlanGone = 'plan_gone';

    // checkout and receipts
    case Checkout = 'checkout';
    case TopupCheckout = 'topup_checkout';
    case CheckoutNoGateway = 'checkout_no_gateway';
    case CheckoutNoMethodForAmount = 'checkout_no_method_for_amount';
    // A payment method support blocked for this customer (its block list), picked from a checkout drawn before
    case CheckoutMethodBlocked = 'checkout_method_blocked';
    case CheckoutFree = 'checkout_free';
    // «پرداخت به ازای مصرف»: a usage plan's checkout, and its button when it has no creation fee
    case CheckoutUsage = 'checkout_usage';
    case CheckoutUsageFree = 'checkout_usage_free';
    case CheckoutPlanNote = 'checkout_plan_note';
    case CheckoutDiscount = 'checkout_discount';
    case CheckoutBeforeDiscount = 'checkout_before_discount';
    // «هدیه همراه خرید»: what the order brings, under its price; the gift picked where the customer picks one, each to
    // pick and the one picked; and when they changed before paying
    case CheckoutGifts = 'checkout_gifts';
    case CheckoutGiftPicked = 'checkout_gift_picked';
    case CheckoutGiftButton = 'checkout_gift_button';
    case CheckoutGiftChosen = 'checkout_gift_chosen';
    case CheckoutGiftsChanged = 'checkout_gifts_changed';
    // A way to pay whose gateway is asked in another currency (NOWPayments' dollars): what it asks for this checkout
    case CheckoutMethodCurrency = 'checkout_method_currency';
    case CheckoutName = 'checkout_name';
    case CheckoutNamePattern = 'checkout_name_pattern';
    case CheckoutNameSequential = 'checkout_name_sequential';
    case CheckoutNameRandom = 'checkout_name_random';
    case CheckoutNameCustom = 'checkout_name_custom';
    case CheckoutNameAsk = 'checkout_name_ask';
    case CheckoutNameRefused = 'checkout_name_refused';
    case DiscountCodeButton = 'discount_code_button';
    case DiscountCodeRemove = 'discount_code_remove';
    case DiscountCodeAsk = 'discount_code_ask';
    // … with the codes the customer was given with their purchases, one tap each
    case DiscountCodeOwn = 'discount_code_own';
    case DiscountCodeOwnButton = 'discount_code_own_button';
    case DiscountCodeRefused = 'discount_code_refused';
    case DiscountCodeDropped = 'discount_code_dropped';
    case DiscountCodeLost = 'discount_code_lost';
    case OrderNotPending = 'order_not_pending';
    case PayInsufficient = 'pay_insufficient';
    case PayFailed = 'pay_failed';
    case CardInstructions = 'card_instructions';
    case CardBank = 'card_bank';
    case CardCopyNumber = 'card_copy_number';
    case CardCopyAmount = 'card_copy_amount';
    case CardToSupport = 'card_to_support';
    case CardToSupportAuto = 'card_to_support_auto';
    case CardToSupportButton = 'card_to_support_button';
    case PayInstructionsSuffix = 'pay_instructions_suffix';
    case PayInstructionsAuto = 'pay_instructions_auto';
    // When an unpaid order is dropped, shown while that is within a day
    case OrderDeadline = 'order_deadline';
    case PayOnline = 'pay_online';
    case PayOnlineDeadline = 'pay_online_deadline';
    case PayOnlineFee = 'pay_online_fee';
    // The sum the gateway's page asks in its own currency, when that is not Toman
    case PayOnlineCurrency = 'pay_online_currency';
    case PayOnlineCard = 'pay_online_card';
    case PayOnlineCardHolder = 'pay_online_card_holder';
    // A gateway asked with what the customer's return names (GatewayRegistry::namedByReturn()): under its page's message …
    case PayOnlineReturn = 'pay_online_return';
    case PayOnlineButton = 'pay_online_button';
    case PayOnlineCheck = 'pay_online_check';
    case PayOnlineWaiting = 'pay_online_waiting';
    case PayOnlineReviewing = 'pay_online_reviewing';
    // … of a gateway asked with what the customer's return names, while none is kept
    case PayOnlineReviewingReturn = 'pay_online_reviewing_return';
    // … while its page still takes the rest of a sum paid in part (OnlinePayments::takesRest())
    case PayOnlineReviewingRest = 'pay_online_reviewing_rest';
    // Under it at the checkout, while its page still takes the rest of a sum paid in part
    case PayOnlineRest = 'pay_online_rest';
    // Its money in at the gateway, and its page not to be shown again (PaymentConfirmingException)
    case PayOnlineConfirming = 'pay_online_confirming';
    case PayOnlinePaid = 'pay_online_paid';
    case PayOnlineAlreadyPaid = 'pay_online_already_paid';
    case PayOnlineDone = 'pay_online_done';
    case PayOnlineClosed = 'pay_online_closed';
    case PayOnlineHeld = 'pay_online_held';
    case PayOnlineHeldMoneyBack = 'pay_online_held_money_back';
    case PayOnlineHeldMoneyBackEmail = 'pay_online_held_money_back_email';
    case PayOnlineUnreachable = 'pay_online_unreachable';
    // Opened under a merchant code or key its method no longer has (GatewayRegistry::credentialMoved())
    case PayOnlineCredentialMoved = 'pay_online_credential_moved';
    // A gateway that answers only with what the customer's return names, none came (OnlineVerdict::$unasked)
    case PayOnlineUnasked = 'pay_online_unasked';
    case PayOnlineClosedUnasked = 'pay_online_closed_unasked';
    // A payment made straight on a blockchain: what to send where, in place of an online gateway's page
    case PayCoin = 'pay_coin';
    case PayCoinMemo = 'pay_coin_memo';
    case PayCoinCopyAmount = 'pay_coin_copy_amount';
    case PayCoinCopyAddress = 'pay_coin_copy_address';
    case PayCoinCopyMemo = 'pay_coin_copy_memo';
    case PayCoinPage = 'pay_coin_page';
    case PayCoinWaiting = 'pay_coin_waiting';
    case PayCoinConfirming = 'pay_coin_confirming';
    // A transfer of less than the sum: while its page is open — its network answering, or not —, and once its time is over
    case PayCoinShort = 'pay_coin_short';
    case PayCoinShortUnread = 'pay_coin_short_unread';
    case PayCoinShortOver = 'pay_coin_short_over';
    case PayCoinUnreachable = 'pay_coin_unreachable';
    case PayCoinClosed = 'pay_coin_closed';
    // … and the hash of the transfer, given by its payer (TransactionHashHandler)
    case PayCoinHash = 'pay_coin_hash';
    case PayCoinHashHint = 'pay_coin_hash_hint';
    case PayCoinHashAsk = 'pay_coin_hash_ask';
    case PayCoinHashRefused = 'pay_coin_hash_refused';
    case PayCoinHashNotFound = 'pay_coin_hash_not_found';
    case PayCoinHashClosed = 'pay_coin_hash_closed';
    case PayCoinHashKept = 'pay_coin_hash_kept';
    // … of a payment a transfer of less came for, the whole sum still to be sent: its network answering, or not
    case PayCoinHashShort = 'pay_coin_hash_short';
    case PayCoinHashShortKept = 'pay_coin_hash_short_kept';
    case PayCoinHashUnkept = 'pay_coin_hash_unkept';
    case ReceiptInReview = 'receipt_in_review';
    // A receipt refused: its method is blocked for the customer, or its order expired meanwhile
    case ReceiptBlocked = 'receipt_blocked';
    case ReceiptOrderExpired = 'receipt_order_expired';
    case ReceiptWaiting = 'receipt_waiting';
    case ReceiptWaitingAuto = 'receipt_waiting_auto';
    case ReceiptNotImage = 'receipt_not_image';
    case ReceiptReceived = 'receipt_received';
    case ReceiptReceivedTimed = 'receipt_received_timed';
    case ReceiptOutcomeSubscription = 'receipt_outcome_subscription';
    case ReceiptOutcomeRenewal = 'receipt_outcome_renewal';
    case ReceiptOutcomeTopup = 'receipt_outcome_topup';
    case ReceiptOutcomeExtraTraffic = 'receipt_outcome_extra_traffic';
    case ReceiptOutcomeExtraTime = 'receipt_outcome_extra_time';
    case ReceiptOutcomeExtraDevices = 'receipt_outcome_extra_devices';
    case PayProcessing = 'pay_processing';

    // delivery and what support decided about a payment
    case PaySuccess = 'pay_success';
    // «هدیه همراه خرید»: what the order gave, under its delivery's message — of the time and traffic said there, on its
    // way, for a friend, drawn from a lucky box, not given —, and a free service's own message
    case OrderGifts = 'order_gifts';
    case OrderGiftCounted = 'order_gift_counted';
    case OrderGiftCountedLater = 'order_gift_counted_later';
    case OrderGiftComing = 'order_gift_coming';
    case OrderGiftDue = 'order_gift_due';
    case OrderGiftForFriend = 'order_gift_for_friend';
    case OrderGiftBox = 'order_gift_box';
    case OrderGiftNotGiven = 'order_gift_not_given';
    case GiftService = 'gift_service';
    // «پرداخت به ازای مصرف»: after the delivery of a metered service made switched off — its buyer's wallet empty, or for
    // a while (an agent's shop out of the agent's traffic)
    case UsageStartedOff = 'usage_started_off';
    case UsageStartedPaused = 'usage_started_paused';
    // A server delivering configs («تحویل سرویس»): the configs in place of the card, or after it when it delivers both;
    // and the stand-in the website and email keep for one that is a file
    case PaySuccessConfigs = 'pay_success_configs';
    case ConfigsFollowUp = 'configs_follow_up';
    case ConfigFileKeptElsewhere = 'config_file_kept_elsewhere';
    // A server delivering the username and password: them in place of the card, or after it when it delivers the link
    // too; each line of `%credentials%`, the words when none were read, and the stand-in the website and email keep
    case PaySuccessCredentials = 'pay_success_credentials';
    case CredentialsFollowUp = 'credentials_follow_up';
    case CredentialsUsername = 'credentials_username';
    case CredentialsPassword = 'credentials_password';
    case CredentialsUnavailable = 'credentials_unavailable';
    case CredentialsKeptElsewhere = 'credentials_kept_elsewhere';
    // what was done, when the message of it could not be sent: OwedMessages
    case DeliveryUnsent = 'delivery_unsent';
    case DoneUnsent = 'done_unsent';
    case MessageComing = 'message_coming';
    case PayProvisionFailed = 'pay_provision_failed';
    case PayFirstPurchaseUsed = 'pay_first_purchase_used';
    case PayServiceChangedHands = 'pay_service_changed_hands';
    case ReceiptRejected = 'receipt_rejected';
    case PaymentCredited = 'payment_credited';
    case PaymentHeld = 'payment_held';
    case PaymentUnconfirmed = 'payment_unconfirmed';
    case PaymentUnconfirmedCoin = 'payment_unconfirmed_coin';
    case PaymentMoneyBack = 'payment_money_back';
    case PaymentMoneyBackEmail = 'payment_money_back_email';
    case OrderCancelledByAdmin = 'order_cancelled_by_admin';
    case PaymentRefunded = 'payment_refunded';
    case FreeOrderRefunded = 'free_order_refunded';
    case PaymentRefundedService = 'payment_refunded_service';
    case PaymentRefundedTakenBack = 'payment_refunded_taken_back';
    case PaymentRefundedDevicesTakenBack = 'payment_refunded_devices_taken_back';
    case PaymentRefundedGiftMoney = 'payment_refunded_gift_money';
    case PaymentRefundedGifts = 'payment_refunded_gifts';
    case TopupRefunded = 'topup_refunded';
    case TopupRefundedUndelivered = 'topup_refunded_undelivered';
    case AdminNote = 'admin_note';
    case PaymentReminder = 'payment_reminder';
    case PaymentReminderToSupport = 'payment_reminder_to_support';
    case PaymentReminderRejected = 'payment_reminder_rejected';
    case PayAgain = 'pay_again';
    case SendReceipt = 'send_receipt';

    // «سرویس‌های من»
    case SubscriptionsTitle = 'subscriptions_title';
    case SubscriptionsPage = 'subscriptions_page';
    case SubscriptionsEmpty = 'subscriptions_empty';
    case ServiceButton = 'service_button';
    case ServiceUsageButton = 'service_usage_button';
    case PageNext = 'page_next';
    case PagePrev = 'page_prev';

    // «➕ افزودن سرویس»: a service added by its link (the main bot only)
    case ClaimButton = 'claim_button';
    case ClaimPrompt = 'claim_prompt';
    case ClaimAdded = 'claim_added';
    case ClaimOff = 'claim_off';
    case ClaimNotALink = 'claim_not_a_link';
    case ClaimNotFound = 'claim_not_found';
    case ClaimTaken = 'claim_taken';
    case ClaimYours = 'claim_yours';
    case ClaimNoLink = 'claim_no_link';
    case ClaimUnavailable = 'claim_unavailable';
    case ClaimMetered = 'claim_metered';
    case ClaimNameClash = 'claim_name_clash';
    case ClaimWait = 'claim_wait';

    // one service's screen
    case ServiceDetails = 'service_details';
    case ServiceRotateHint = 'service_rotate_hint';
    case ServiceCredentials = 'service_credentials';
    case ServiceStale = 'service_stale';
    case ServiceRemoval = 'service_removal';
    case ServiceTestRemoval = 'service_test_removal';
    // A renewal of the service delivered whose period has not begun (CustomerRenewal::replaces())
    case ServiceRenewedAhead = 'service_renewed_ahead';
    case ServiceRenewedAheadWaiting = 'service_renewed_ahead_waiting';
    case ServiceStatusActive = 'service_status_active';
    case ServiceStatusDisabled = 'service_status_disabled';
    case ServiceStatusExpired = 'service_status_expired';
    case ServiceStatusDepleted = 'service_status_depleted';
    case ServiceStatusDeleted = 'service_status_deleted';
    // Frozen with its server («توقف سرویس‌ها»)
    case ServiceStatusFrozen = 'service_status_frozen';
    case ServiceFrozenHint = 'service_frozen_hint';
    case ServiceFrozenUnpaidHint = 'service_frozen_unpaid_hint';
    // «پرداخت به ازای مصرف»: a metered service's screen, its states, its traffic in every text about it, its own delete
    case ServiceUsageDetails = 'service_usage_details';
    case ServiceUsageOffHint = 'service_usage_off_hint';
    case ServiceUsageRemoval = 'service_usage_removal';
    case ServiceStatusUsageOn = 'service_status_usage_on';
    case ServiceStatusUsageOff = 'service_status_usage_off';
    case ServiceStatusUsagePaused = 'service_status_usage_paused';
    case ServiceUsageTraffic = 'service_usage_traffic';
    case ServiceUsageTerm = 'service_usage_term';
    case ServiceDelete = 'service_delete';
    case ServiceDeleteConfirm = 'service_delete_confirm';
    case ServiceDeleteYes = 'service_delete_yes';
    case ServiceDeleteExpired = 'service_delete_expired';
    case ServiceDeleteDone = 'service_delete_done';
    case ServiceDeleteFailed = 'service_delete_failed';
    case ServiceUnused = 'service_unused';
    case ServiceNeverConnected = 'service_never_connected';
    case ServiceOnline = 'service_online';
    case ServiceOffline = 'service_offline';
    case ServiceUnknown = 'service_unknown';
    case ServiceNotFound = 'service_not_found';
    case ServiceInactive = 'service_inactive';
    case ServiceRefreshed = 'service_refreshed';
    case ServiceRefreshFailed = 'service_refresh_failed';
    case ServiceRefresh = 'service_refresh';
    case ServiceLink = 'service_link';
    case ServiceRenew = 'service_renew';
    case ServiceTransfer = 'service_transfer';
    case TransferAsk = 'transfer_ask';
    case TransferRecipientRefused = 'transfer_recipient_refused';
    case TransferRefused = 'transfer_refused';
    case TransferConfirm = 'transfer_confirm';
    case TransferYes = 'transfer_yes';
    case TransferExpired = 'transfer_expired';
    case TransferDone = 'transfer_done';
    case ServiceReceived = 'service_received';
    case ServiceReceivedLinkChange = 'service_received_link_change';
    case ServiceReport = 'service_report';
    case ServiceTutorial = 'service_tutorial';
    case ServiceRotate = 'service_rotate';
    case ServiceBack = 'service_back';
    case LinkRequested = 'link_requested';
    // «📄 کانفیگ‌ها»: the service's configs, each on its own, and a QR code of each
    case ServiceConfigsButton = 'service_configs_button';
    case ConfigsRequested = 'configs_requested';
    case ConfigsQrButton = 'configs_qr_button';
    case ConfigsUnavailable = 'configs_unavailable';
    case ConfigsNotHandedOver = 'configs_not_handed_over';
    // … listed one button each — handed over, or inside the link —, and one config with its own link and QR code
    case ConfigsList = 'configs_list';
    case LinkConfigsList = 'link_configs_list';
    case ConfigButton = 'config_button';
    case ConfigUnnamed = 'config_unnamed';
    case ConfigsLinksButton = 'configs_links_button';
    case ConfigShown = 'config_shown';
    case ConfigQrButton = 'config_qr_button';
    case ConfigsBackButton = 'configs_back_button';
    case ConfigChanged = 'config_changed';

    // «تغییر لینک»
    case ServiceRotateConfirm = 'service_rotate_confirm';
    case ServiceRotateYes = 'service_rotate_yes';
    case ServiceRotateExpired = 'service_rotate_expired';
    case ServiceRotated = 'service_rotated';
    case ServiceRotateFailed = 'service_rotate_failed';
    case ServiceRotateUnsure = 'service_rotate_unsure';
    case ServiceRotatedUnsent = 'service_rotated_unsent';
    case LinkRotated = 'link_rotated';
    case ConfigsRotated = 'configs_rotated';
    case CredentialsRotated = 'credentials_rotated';

    // what support did to a service
    case ServiceDisabledBySupport = 'service_disabled_by_support';
    case ServiceEnabledBySupport = 'service_enabled_by_support';
    case ServiceEnabledStillOff = 'service_enabled_still_off';
    case ServiceFrozen = 'service_frozen';
    case ServiceUnfrozen = 'service_unfrozen';
    case ServiceMoved = 'service_moved';
    case ServiceMovedConfigs = 'service_moved_configs';
    case ServiceMovedCredentials = 'service_moved_credentials';
    case ServiceDeletedBySupport = 'service_deleted_by_support';
    // What a prorated refund gave back with the delete, in the delete notice
    case ServiceDeletedRefund = 'service_deleted_refund';
    case ServiceTransferredBySupport = 'service_transferred_by_support';
    case ServiceTransferredOrders = 'service_transferred_orders';
    case ServiceGranted = 'service_granted';

    // renewal and «تمدید خودکار»
    case RenewChoose = 'renew_choose';
    case RenewNothing = 'renew_nothing';
    case RenewPickPlan = 'renew_pick_plan';
    case RenewCategoryPlans = 'renew_category_plans';
    case RenewNoPlans = 'renew_no_plans';
    case RenewCheckout = 'renew_checkout';
    // «تمدید زودهنگام»: what renewing by a day brings, on the service's screen and in its reminder
    case RenewEarlyGifts = 'renew_early_gifts';
    // What a renewal replaces (the renewals ahead), appended under its checkout; and when it changed before paying
    case RenewalReplaces = 'renewal_replaces';
    case RenewalChanged = 'renewal_changed';
    // «🔁 تمدید با پلن دیگر», the own plan among the plans to pick, and «تغییر پلن: A ← B»
    case RenewOtherPlan = 'renew_other_plan';
    case RenewCurrentPlan = 'renew_current_plan';
    case RenewPlanChange = 'renew_plan_change';
    case RenewMethodButton = 'renew_method_button';
    case RenewMethodChosen = 'renew_method_chosen';
    case RenewUnavailable = 'renew_unavailable';
    case RenewNotYet = 'renew_not_yet';
    case RenewUnderWay = 'renew_under_way';
    case RenewFrozen = 'renew_frozen';
    case RenewClosed = 'renew_closed';
    // «پرداخت به ازای مصرف»: a metered service is never renewed, nor renews itself
    case UsageRenewRefused = 'usage_renew_refused';
    case UsageAutoRenewRefused = 'usage_auto_renew_refused';
    case ServiceAutoRenewOn = 'service_auto_renew_on';
    case ServiceAutoRenewOff = 'service_auto_renew_off';
    case AutoRenewEnabled = 'auto_renew_enabled';
    case AutoRenewDisabled = 'auto_renew_disabled';
    case AutoRenewUnavailable = 'auto_renew_unavailable';
    case AutoRenewed = 'auto_renewed';
    case AutoRenewShort = 'auto_renew_short';
    case Renewed = 'renewed';
    case RenewalLeftoverUntil = 'renewal_leftover_until';
    case RenewalLeftoverCarried = 'renewal_leftover_carried';
    case RenewalDevicesFrom = 'renewal_devices_from';
    case RenewFailed = 'renew_failed';
    case RenewalNotDelivered = 'renewal_not_delivered';
    case RenewalNotDeliveredCredited = 'renewal_not_delivered_credited';
    case RenewalNotDeliveredFree = 'renewal_not_delivered_free';
    // Said in place of the checkout when the renewal just paid went to the wallet instead
    case RenewalToWallet = 'renewal_to_wallet';
    case RenewalToWalletCredited = 'renewal_to_wallet_credited';
    case RenewalToWalletFree = 'renewal_to_wallet_free';
    // Under the renewal's confirmation: the renewals ahead it replaced
    case RenewedReplaced = 'renewed_replaced';

    // «حجم، زمان و کاربر اضافه»
    case ServiceExtraTraffic = 'service_extra_traffic';
    case ServiceExtraTime = 'service_extra_time';
    case ServiceExtraDevices = 'service_extra_devices';
    case ExtraTrafficMenu = 'extra_traffic_menu';
    case ExtraTrafficTyped = 'extra_traffic_typed';
    case ExtraTimeMenu = 'extra_time_menu';
    case ExtraTimeRestart = 'extra_time_restart';
    case ExtraTimeTyped = 'extra_time_typed';
    case ExtraDevicesMenu = 'extra_devices_menu';
    case ExtraDevicesTyped = 'extra_devices_typed';
    case ExtraOption = 'extra_option';
    case ExtraInvalid = 'extra_invalid';
    case ExtraTrafficCheckout = 'extra_traffic_checkout';
    case ExtraTimeCheckout = 'extra_time_checkout';
    case ExtraDevicesCheckout = 'extra_devices_checkout';
    case ExtraUnavailable = 'extra_unavailable';
    case UsageExtrasRefused = 'usage_extras_refused';
    case ExtraTrafficAdded = 'extra_traffic_added';
    case ExtraTimeAdded = 'extra_time_added';
    case ExtraDevicesAdded = 'extra_devices_added';
    case ExtraFailed = 'extra_failed';

    // «یادآوری»
    case ExpiryReminder = 'expiry_reminder';
    case TrafficReminder = 'traffic_reminder';
    case ExpiryReminderClosed = 'expiry_reminder_closed';
    case TrafficReminderClosed = 'traffic_reminder_closed';
    case ReminderAutoRenewHint = 'reminder_auto_renew_hint';
    case ReminderOpenService = 'reminder_open_service';

    // «پرداخت به ازای مصرف»: the wallet covering little more of a metered service, the service switched off for it, on again
    case UsageLow = 'usage_low';
    case UsageOff = 'usage_off';
    case UsagePaused = 'usage_paused';
    case UsageOn = 'usage_on';
    case UsageDeleted = 'usage_deleted';

    // the wallet
    case WalletBalance = 'wallet_balance';
    case WalletHistory = 'wallet_history';
    case WalletHistoryCredit = 'wallet_history_credit';
    case WalletHistoryDebit = 'wallet_history_debit';
    case WalletNoHistory = 'wallet_no_history';
    case WalletTopup = 'wallet_topup';
    case WalletSend = 'wallet_send';
    case WalletSendAsk = 'wallet_send_ask';
    case WalletSendRecipientRefused = 'wallet_send_recipient_refused';
    case WalletSendRefused = 'wallet_send_refused';
    case WalletSendAmount = 'wallet_send_amount';
    case WalletSendAmountInvalid = 'wallet_send_amount_invalid';
    case WalletSendConfirm = 'wallet_send_confirm';
    case WalletSendYes = 'wallet_send_yes';
    case WalletSendExpired = 'wallet_send_expired';
    case WalletSendDone = 'wallet_send_done';
    case WalletSent = 'wallet_sent';
    case WalletReceived = 'wallet_received';
    case WalletCharged = 'wallet_charged';
    case TopupPick = 'topup_pick';
    case TopupCustom = 'topup_custom';
    case TopupAsk = 'topup_ask';
    case TopupInvalid = 'topup_invalid';
    case TopupFailed = 'topup_failed';
    case WalletCredit = 'wallet_credit';
    case WalletUsageLine = 'wallet_usage_line';

    // «زیرمجموعه‌گیری»
    case ReferralScreen = 'referral_screen';
    case ReferralTermsEvery = 'referral_terms_every';
    case ReferralTermsFirst = 'referral_terms_first';
    case ReferralTermsRenewal = 'referral_terms_renewal';
    case ReferralTermsNoRenewal = 'referral_terms_no_renewal';
    case ReferralTermsGiftBoth = 'referral_terms_gift_both';
    case ReferralTermsGiftYou = 'referral_terms_gift_you';
    case ReferralTermsGiftFriend = 'referral_terms_gift_friend';
    case ReferralTermsReward = 'referral_terms_reward';
    case ReferralShare = 'referral_share';
    case ReferralOff = 'referral_off';
    case ReferralJoined = 'referral_joined';
    case ReferralCommission = 'referral_commission';
    case ReferralCommissionTakenBack = 'referral_commission_back';
    case ReferralStartGiftReferrer = 'referral_start_gift_referrer';
    case ReferralStartGiftInvitee = 'referral_start_gift_invitee';
    case ReferralRewarded = 'referral_rewarded';

    // «نمایندگی»: the request, support's decisions, the agent's account — their traffic, their bot, their panel
    case AgencyOff = 'agency_off';
    case AgencyTerms = 'agency_terms';
    case AgencyLevelLine = 'agency_level_line';
    case AgencyNoLevels = 'agency_no_levels';
    case AgencyApply = 'agency_apply';
    case AgencyAskNote = 'agency_ask_note';
    case AgencyNoteInvalid = 'agency_note_invalid';
    case AgencyRequested = 'agency_requested';
    case AgencyPending = 'agency_pending';
    case AgencyApproved = 'agency_approved';
    case AgencyRejected = 'agency_rejected';
    case AgencyChanged = 'agency_changed';
    case AgencyRevoked = 'agency_revoked';
    case AgencyPanel = 'agency_panel';
    case AgencyBuyTraffic = 'agency_buy_traffic';
    case AgencyMyBot = 'agency_my_bot';
    case AgencyPanelLogin = 'agency_panel_login';
    case AgencyTraffic = 'agency_traffic';
    case AgencyTrafficButton = 'agency_traffic_button';
    case AgencyTrafficInvalid = 'agency_traffic_invalid';
    case AgencyTrafficCheckout = 'agency_traffic_checkout';
    case AgencyTrafficAdded = 'agency_traffic_added';
    case AgencyTrafficFailed = 'agency_traffic_failed';
    case AgencyTrafficShort = 'agency_traffic_short';
    // An agent's terms of selling: their agency's end, their monthly minimum, their bot's selling suspended and resumed
    case AgencyExpiryLine = 'agency_expiry_line';
    case AgencyMinimumLine = 'agency_minimum_line';
    case AgencyMonthLine = 'agency_month_line';
    case AgencySellingLine = 'agency_selling_line';
    case AgencyExpiring = 'agency_expiring';
    case AgencyMinimumShort = 'agency_minimum_short';
    case AgencySuspended = 'agency_suspended';
    case AgencyResumed = 'agency_resumed';
    // «درخواست تمدید نمایندگی»: the agent asks for their agency's end to be moved on, support decides
    case AgencyRenewalButton = 'agency_renewal_button';
    case AgencyRenewalRequested = 'agency_renewal_requested';
    case AgencyRenewalPending = 'agency_renewal_pending';
    case AgencyRenewed = 'agency_renewed';
    case AgencyRenewalRejected = 'agency_renewal_rejected';
    case ReceiptOutcomeTraffic = 'receipt_outcome_traffic';
    case AgencyNoBot = 'agency_no_bot';
    case AgencyBotNone = 'agency_bot_none';
    case AgencyBotInfo = 'agency_bot_info';
    case AgencyBotRunning = 'agency_bot_running';
    case AgencyBotProblem = 'agency_bot_problem';
    case AgencyBotSaved = 'agency_bot_saved';
    case AgencyBotRefused = 'agency_bot_refused';
    case AgencyLogin = 'agency_login';

    // the customer's account on the shop's website
    case TwoFactorDisabled = 'two_factor_disabled';
    case TwoFactorTurnedOn = 'two_factor_turned_on';
    case TwoFactorTurnedOff = 'two_factor_turned_off';
    case WayInAdded = 'way_in_added';
    case WayInRemoved = 'way_in_removed';
    case PasswordChanged = 'password_changed';
    case AccountMerged = 'account_merged';
    case SecondStepLocked = 'second_step_locked';
    case EmailCodesFailed = 'email_codes_failed';

    // support: its contact, and the tickets — a new one, the customer's own, one of them, and what support told them
    case SupportContact = 'support_contact';
    case SupportUnavailable = 'support_unavailable';
    case TicketNew = 'ticket_new';
    case TicketMine = 'ticket_mine';
    case TicketPickService = 'ticket_pick_service';
    case TicketNoService = 'ticket_no_service';
    case TicketAsk = 'ticket_ask';
    case TicketReportAsk = 'ticket_report_ask';
    case TicketService = 'ticket_service';
    case TicketPictureNeedsWords = 'ticket_picture_needs_words';
    case TicketTextOnly = 'ticket_text_only';
    case TicketTooShort = 'ticket_too_short';
    case TicketRefused = 'ticket_refused';
    case TicketOpened = 'ticket_opened';
    case TicketMessageSent = 'ticket_message_sent';
    case TicketView = 'ticket_view';
    case TicketsTitle = 'tickets_title';
    case TicketsEmpty = 'tickets_empty';
    case TicketButtonOpen = 'ticket_button_open';
    case TicketButtonAnswered = 'ticket_button_answered';
    case TicketButtonClosed = 'ticket_button_closed';
    case TicketScreen = 'ticket_screen';
    case TicketStatusOpen = 'ticket_status_open';
    case TicketStatusAnswered = 'ticket_status_answered';
    case TicketStatusClosed = 'ticket_status_closed';
    case TicketRating = 'ticket_rating';
    case TicketEarlier = 'ticket_earlier';
    case TicketFromCustomer = 'ticket_from_customer';
    case TicketFromSupport = 'ticket_from_support';
    case TicketMessagePicture = 'ticket_message_picture';
    case TicketPictureRemoved = 'ticket_picture_removed';
    case TicketPicture = 'ticket_picture';
    case TicketPictureCaption = 'ticket_picture_caption';
    case TicketPictureGone = 'ticket_picture_gone';
    case TicketPictureKept = 'ticket_picture_kept';
    case TicketNotFound = 'ticket_not_found';
    case TicketReply = 'ticket_reply';
    case TicketReplyAsk = 'ticket_reply_ask';
    case TicketReplyReopens = 'ticket_reply_reopens';
    case TicketClose = 'ticket_close';
    case TicketClosedByCustomer = 'ticket_closed_by_customer';
    case TicketAlreadyClosed = 'ticket_already_closed';
    case TicketRate = 'ticket_rate';
    case TicketRateAsk = 'ticket_rate_ask';
    case TicketStar = 'ticket_star';
    case TicketRatedThanks = 'ticket_rated_thanks';
    case TicketRateUnavailable = 'ticket_rate_unavailable';
    case TicketAnswered = 'ticket_answered';
    case TicketAnswerPicture = 'ticket_answer_picture';
    case TicketClosed = 'ticket_closed';
    case SupportMessage = 'support_message';

    // gift codes («🎁 کد هدیه»)
    case GiftCodeAsk = 'gift_code_ask';
    case GiftCodeOff = 'gift_code_off';
    case GiftCodeWallet = 'gift_code_wallet';
    case GiftCodePlan = 'gift_code_plan';
    case GiftCodePlanPending = 'gift_code_plan_pending';
    case GiftCodeUnknown = 'gift_code_unknown';
    case GiftCodeTaken = 'gift_code_taken';
    case GiftCodeYours = 'gift_code_yours';
    case GiftCodeExpired = 'gift_code_expired';
    case GiftCodeUnavailable = 'gift_code_unavailable';
    case GiftCodeWait = 'gift_code_wait';

    // the lucky wheel («🎡 گردونه شانس»)
    case WheelScreen = 'wheel_screen';
    case WheelPrizeLine = 'wheel_prize_line';
    case WheelCost = 'wheel_cost';
    case WheelFree = 'wheel_free';
    case WheelNext = 'wheel_next';
    case WheelSpinButton = 'wheel_spin_button';
    case WheelOff = 'wheel_off';
    case WheelBuyersOnly = 'wheel_buyers_only';
    case WheelEmpty = 'wheel_empty';
    case WheelTooSoon = 'wheel_too_soon';
    case WheelChanged = 'wheel_changed';
    case WheelShort = 'wheel_short';
    case WheelSlice = 'wheel_slice';
    case WheelSliceCurrent = 'wheel_slice_current';
    case WheelWon = 'wheel_won';
    case WheelGivenWallet = 'wheel_given_wallet';
    case WheelGivenService = 'wheel_given_service';
    case WheelGivenPlan = 'wheel_given_plan';
    case WheelGivenPlanPending = 'wheel_given_plan_pending';
    case WheelNothing = 'wheel_nothing';
    case WheelFailed = 'wheel_failed';
    case WheelRefunded = 'wheel_refunded';
    case WheelUnsure = 'wheel_unsure';
    // what became of a prize of traffic or days whose server gave no answer: the wheel's or the nightly draw's
    case PrizeAdded = 'prize_added';
    case WheelNotAdded = 'wheel_not_added';

    // free test accounts («🧪 اکانت تست»)
    case TestScreen = 'test_screen';
    case TestServerLine = 'test_server_line';
    case TestOnHold = 'test_on_hold';
    case TestOff = 'test_off';
    case TestNewcomersOnly = 'test_newcomers_only';
    case TestUsed = 'test_used';
    case TestUsedUntil = 'test_used_until';
    case TestDailyLimit = 'test_daily_limit';
    case TestNoServer = 'test_no_server';
    case TestBuyButton = 'test_buy_button';
    case TestDelivered = 'test_delivered';
    case TestDeliveredConfigs = 'test_delivered_configs';
    case TestDeliveredCredentials = 'test_delivered_credentials';
    case TestUnsent = 'test_unsent';
    case TestFailed = 'test_failed';
    case TestPlanName = 'test_plan_name';
    case NoPlanName = 'no_plan_name';

    // loyalty tiers, cashback and the nightly draw («سطح وفاداری»، «کش‌بک»، «قرعه‌کشی شبانه»)
    case LoyaltyTierLine = 'loyalty_tier_line';
    case LoyaltyTierClimb = 'loyalty_tier_climb';
    case LoyaltyNoTier = 'loyalty_no_tier';
    case LoyaltyTierUp = 'loyalty_tier_up';
    case LoyaltyPerkDiscount = 'loyalty_perk_discount';
    case LoyaltyPerkCashback = 'loyalty_perk_cashback';
    case CashbackEarned = 'cashback_earned';
    case CashbackTakenBack = 'cashback_taken_back';
    // «هدیه همراه خرید»: gifts that came after their order's own message
    case PurchaseGifts = 'purchase_gifts';
    case LotteryWon = 'lottery_won';
    case LotteryUnsure = 'lottery_unsure';
    case LotteryNotAdded = 'lottery_not_added';

    public function spec(): TextSpec
    {
        return TextCatalog::spec($this);
    }
}
