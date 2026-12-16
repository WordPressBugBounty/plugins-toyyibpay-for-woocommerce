<?php
/**
 * Bill Inquiry/Requery Handler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Callbacks are effectively delivered once — a non-2xx reply queues a retry that
 * does not fire in practice — so requery is the real safety net. A payer can take
 * several minutes, and FPX B2B can sit pending until an approver acts, so poll
 * across a full day rather than giving up after one attempt.
 */
if ( ! defined( 'TFW_MAX_REQUERY_ATTEMPTS' ) ) {
	define( 'TFW_MAX_REQUERY_ATTEMPTS', 25 );
}

/**
 * Delay before the attempt following the one that just ran.
 *
 * Combined with the initial 5-6 minute delay set at checkout, this gives
 * roughly: 5 min, 15 min, 1 hour, then hourly out to 24 hours.
 *
 * @param int $attempt Attempt that has just completed.
 * @return int Seconds.
 */
function tfw_get_requery_delay( $attempt ) {
	if ( 0 === (int) $attempt ) {
		return 10 * MINUTE_IN_SECONDS;
	}

	if ( 1 === (int) $attempt ) {
		return 45 * MINUTE_IN_SECONDS;
	}

	return HOUR_IN_SECONDS;
}

/**
 * Schedule a bill inquiry.
 *
 * @param string $bill_code
 * @param int    $order_id
 * @param int    $attempt
 * @param int    $delay Seconds from now.
 */
function tfw_schedule_bill_inquiry( $bill_code, $order_id, $attempt, $delay ) {
	if ( (int) $attempt > TFW_MAX_REQUERY_ATTEMPTS ) {
		return;
	}

	$arguments = array( $bill_code, $order_id, (int) $attempt );

	// Action Scheduler is bundled with WooCommerce and survives missed cron runs.
	if ( function_exists( 'as_schedule_single_action' ) ) {
		as_schedule_single_action( time() + $delay, 'bill_inquiry', $arguments, 'toyyibpay' );
	} else {
		wp_schedule_single_event( time() + $delay, 'bill_inquiry', $arguments );
	}
}

/**
 * Schedule the attempt that follows the one that just ran.
 *
 * @param string $bill_code
 * @param int    $order_id
 * @param int    $attempt
 */
function tfw_schedule_next_bill_inquiry( $bill_code, $order_id, $attempt ) {
	tfw_schedule_bill_inquiry( $bill_code, $order_id, (int) $attempt + 1, tfw_get_requery_delay( $attempt ) );
}

/**
 * Key a transaction by reference AND status.
 *
 * Keying on the reference alone would be wrong: a DuitNow QR payment can be
 * reported as idle (4) and later succeed (1) under the same reference, and that
 * success must not be discarded as a duplicate.
 *
 * @param string $refno
 * @param string $status
 * @return string
 */
function tfw_transaction_key( $refno, $status ) {
	return (string) $refno . '|' . (string) $status;
}

/**
 * Has this transaction already been applied to the order?
 *
 * The same payment can arrive several times: the callback, its retry queue, the
 * DuitNow QR poller and the reconciler are all independent producers.
 *
 * @param WC_Order $order
 * @param string   $refno
 * @param string   $status
 * @return bool
 */
function tfw_is_refno_processed( $order, $refno, $status = '' ) {
	if ( '' === (string) $refno ) {
		return false;
	}

	$processed = $order->get_meta( '_tfw_processed_refnos' );

	return is_array( $processed ) && in_array( tfw_transaction_key( $refno, $status ), $processed, true );
}

/**
 * Record a transaction as applied.
 *
 * @param WC_Order $order
 * @param string   $refno
 * @param string   $status
 */
function tfw_mark_refno_processed( $order, $refno, $status = '' ) {
	if ( '' === (string) $refno ) {
		return;
	}

	$key       = tfw_transaction_key( $refno, $status );
	$processed = $order->get_meta( '_tfw_processed_refnos' );

	if ( ! is_array( $processed ) ) {
		$processed = array();
	}

	if ( in_array( $key, $processed, true ) ) {
		return;
	}

	$processed[] = $key;
	$order->update_meta_data( '_tfw_processed_refnos', $processed );
	$order->save();
}

/**
 * Poll toyyibPay for the outcome of a bill.
 *
 * The $attempt argument defaults to 0 so actions scheduled by earlier plugin
 * versions, which pass only two arguments, keep working.
 *
 * @param string $billCode
 * @param int    $OrderId
 * @param int    $attempt
 */
function bill_inquiry( $billCode, $OrderId, $attempt = 0 ) {

	$order = wc_get_order( $OrderId );

	if ( ! $order ) {
		return;
	}

	// Stop once the order has moved on under its own steam.
	if ( ! in_array( $order->get_status(), array( 'pending', 'cancelled' ), true ) ) {
		return;
	}

	// The bill code here was scheduled by this plugin, so it is trusted.
	$resolved = tfw_sync_bill( $order, $billCode, true );

	if ( ! is_wp_error( $resolved ) && '1' === $resolved['status'] ) {
		return;
	}

	// No transactions yet, or none successful: keep polling. The bill stays
	// payable, so the customer can still retry and succeed on it.
	tfw_schedule_next_bill_inquiry( $billCode, $OrderId, $attempt );
}
add_action( 'bill_inquiry', 'bill_inquiry', 0, 3 );

/**
 * Does this bill belong to this order?
 *
 * A bill code that arrives from outside (an unsigned callback, the return URL)
 * must not be trusted on its own: getBillTransactions has no authentication, so
 * anyone could point an order at some other bill that has been paid.
 *
 * @param WC_Order $order
 * @param string   $bill_code
 * @param array    $transactions Rows from getBillTransactions.
 * @return bool
 */
function tfw_bill_belongs_to_order( $order, $bill_code, $transactions ) {
	$stored = (string) $order->get_meta( '_tfw_bill_code' );

	if ( '' !== $stored && hash_equals( $stored, (string) $bill_code ) ) {
		return true;
	}

	// Orders placed before 2.0.2 have no stored bill code. The plugin sets
	// billExternalReferenceNo to the order ID, and the column is returned
	// whenever the query is scoped with the merchant's secret key.
	foreach ( $transactions as $transaction ) {
		if ( isset( $transaction['billExternalReferenceNo'] ) && (string) $transaction['billExternalReferenceNo'] === (string) $order->get_id() ) {
			return true;
		}
	}

	return false;
}

/**
 * Check a bill against the toyyibPay API now and bring the order up to date.
 *
 * This is the one place an order is completed from API data. The scheduled
 * requery, the customer's return to the store, and callbacks that cannot be
 * authenticated by their hash all use it, so a lost or rejected callback costs
 * minutes rather than leaving the order pending.
 *
 * @param WC_Order $order
 * @param string   $bill_code
 * @param bool     $trusted   True when the bill code comes from this plugin
 *                            rather than from the request.
 * @param int      $timeout   HTTP timeout in seconds.
 * @return array{status:string,invoice_no:string,invoice_nos:array}|WP_Error
 */
function tfw_sync_bill( $order, $bill_code, $trusted = false, $timeout = 30 ) {
	$bill_code = sanitize_text_field( (string) $bill_code );

	if ( '' === $bill_code ) {
		return new WP_Error( 'tfw_no_bill_code', 'No bill code is known for this order.' );
	}

	$transactions = WC_ToyyibPay_Gateway::api_get_bill_transactions( $bill_code, $timeout );

	// "No data found!": nobody has attempted payment yet.
	if ( is_wp_error( $transactions ) ) {
		return $transactions;
	}

	if ( ! $trusted && ! tfw_bill_belongs_to_order( $order, $bill_code, $transactions ) ) {
		wc_get_logger()->warning(
			sprintf( 'Ignored toyyibPay bill %s for order %d: the bill does not belong to this order.', $bill_code, $order->get_id() ),
			array( 'source' => 'toyyibpay' )
		);
		return new WP_Error( 'tfw_bill_mismatch', 'The bill does not belong to this order.' );
	}

	$order_id    = $order->get_id();
	$invoice_nos = array();

	// Record EVERY transaction on the bill that has not been noted yet, not just
	// the one resolve_bill_status() picks. A customer who fails three times
	// produces three transactions, and the merchant should see all three.
	foreach ( $transactions as $transaction ) {
		$t_status  = isset( $transaction['billpaymentStatus'] ) ? (string) $transaction['billpaymentStatus'] : '';
		$t_invoice = isset( $transaction['billpaymentInvoiceNo'] ) ? sanitize_text_field( $transaction['billpaymentInvoiceNo'] ) : '';

		if ( '' === $t_invoice ) {
			continue;
		}

		$invoice_nos[] = $t_invoice;

		if ( tfw_is_refno_processed( $order, $t_invoice, $t_status ) ) {
			continue;
		}

		// A success is noted together with the completion below, so it is only
		// recorded once the amount has been checked.
		if ( '1' === $t_status ) {
			continue;
		}

		$order->add_order_note( tfw_transaction_note( $t_status, $t_invoice, $bill_code, $order_id ) );
		tfw_mark_refno_processed( $order, $t_invoice, $t_status );
	}

	$resolved                = WC_ToyyibPay_Gateway::resolve_bill_status( $transactions );
	$resolved['invoice_nos'] = $invoice_nos;

	if ( '1' !== $resolved['status'] || tfw_is_refno_processed( $order, $resolved['invoice_no'], '1' ) ) {
		return $resolved;
	}

	// billpaymentAmount is the bill amount, excluding any transaction charge.
	$paid_cents  = (int) round( (float) tfw_successful_amount( $transactions, $resolved['invoice_no'] ) * 100 );
	$order_cents = (int) round( (float) $order->get_total() * 100 );

	if ( $paid_cents < $order_cents ) {
		$order->add_order_note( sprintf(
			'toyyibPay reported a successful payment of RM%s, which is less than the order total of RM%s. The order has NOT been completed — please review it manually.<br>Ref. No: %s<br>Bill Code: %s',
			esc_html( number_format( $paid_cents / 100, 2, '.', '' ) ),
			esc_html( $order->get_total() ),
			esc_html( $resolved['invoice_no'] ),
			esc_html( $bill_code )
		) );
		tfw_mark_refno_processed( $order, $resolved['invoice_no'], '1' );
		return $resolved;
	}

	$order->add_order_note( tfw_transaction_note( '1', $resolved['invoice_no'], $bill_code, $order_id ) );
	tfw_mark_refno_processed( $order, $resolved['invoice_no'], '1' );

	if ( in_array( $order->get_status(), array( 'pending', 'cancelled' ), true ) ) {
		$order->payment_complete( $resolved['invoice_no'] );
	}

	return $resolved;
}

/**
 * Amount of the successful transaction with this invoice number.
 *
 * @param array  $transactions
 * @param string $invoice_no
 * @return string
 */
function tfw_successful_amount( $transactions, $invoice_no ) {
	foreach ( $transactions as $transaction ) {
		if ( isset( $transaction['billpaymentInvoiceNo'], $transaction['billpaymentAmount'] )
			&& (string) $transaction['billpaymentInvoiceNo'] === (string) $invoice_no ) {
			return (string) $transaction['billpaymentAmount'];
		}
	}

	return '0';
}

/**
 * Order-note wording for a single toyyibPay transaction.
 *
 * @param string $status     billpaymentStatus.
 * @param string $invoice_no billpaymentInvoiceNo.
 * @param string $bill_code
 * @param int    $order_id
 * @return string
 */
function tfw_transaction_note( $status, $invoice_no, $bill_code, $order_id ) {
	switch ( (string) $status ) {
		case '1':
			$headline = 'Payment successfully made via toyyibPay.';
			break;
		case '3':
			$headline = 'toyyibPay reported a failed payment attempt.';
			break;
		case '4':
			$headline = 'A toyyibPay payment was started but never completed.';
			break;
		case '5':
			$headline = 'toyyibPay reported this payment as refunded.';
			break;
		default:
			$headline = 'toyyibPay reported a payment that is still pending.';
			break;
	}

	return $headline . '<br>
	Ref. No: ' . esc_html( $invoice_no ) . '
	<br>Bill Code: ' . esc_html( $bill_code ) . '
	<br>Order ID: ' . $order_id;
}
