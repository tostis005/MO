<?php
/**
 * Plugin Name: EMDO — CIF/NIF en correo de nuevo pedido
 * Description: Incluye el dato fiscal guardado cuando se ha solicitado factura, solo en el correo interno de nuevo pedido.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The checkout fields were confirmed on the live shop (WooCommerce Checkout Manager).
 * Read order metadata via WooCommerce CRUD (also compatible with HPOS).
 */
function emdo_invoice_email_tax_id_20261202( $order ): string {
	if ( ! $order instanceof WC_Order ) {
		return '';
	}

	$requested = false;
	foreach ( array( '_billing_wooccm11', 'billing_wooccm11' ) as $key ) {
		$value = $order->get_meta( $key, true );
		if ( is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'on', 'true', 'checked', 'si', 'sí' ), true ) ) {
			$requested = true;
			break;
		}
	}

	if ( ! $requested ) {
		return '';
	}

	foreach ( array( '_billing_wooccm12', 'billing_wooccm12' ) as $key ) {
		$value = $order->get_meta( $key, true );
		if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			return sanitize_text_field( (string) $value );
		}
	}

	return '';
}

/**
 * Do not add the fiscal identifier to other recipients, order notes, or frontend pages.
 */
function emdo_invoice_email_render_tax_id_20261202( $order, $sent_to_admin, $plain_text, $email ): void {
	if ( ! $sent_to_admin || ! $email instanceof WC_Email || 'new_order' !== $email->id ) {
		return;
	}

	$tax_id = emdo_invoice_email_tax_id_20261202( $order );
	if ( '' === $tax_id ) {
		return;
	}

	if ( $plain_text ) {
		echo "\n" . 'CIF/NIF: ' . $tax_id . "\n";
	} else {
		echo '<p><strong>CIF/NIF:</strong> ' . esc_html( $tax_id ) . '</p>';
	}
}

add_action( 'woocommerce_email_order_meta', 'emdo_invoice_email_render_tax_id_20261202', 30, 4 );
