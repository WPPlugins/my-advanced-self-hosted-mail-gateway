function save_admin_settings() {
	// alert('hello');

	if (jQuery('#save_settings_button').length>0) {
		jQuery('#save_settings_button').text('Please wait...').prop('disabled', true);
		//jQuery('.wpio-row input').prop('disabled', true);
		//jQuery('.wpio-row select').prop('disabled', true);
	}
	if (jQuery('#activate_wpmailio_button').length>0) {
		jQuery('#activate_wpmailio_button').prop('disabled', true);
	}
	if (jQuery('#deactivate_wpmailio_button').length>0) {
		jQuery('#deactivate_wpmailio_button').prop('disabled', true);	
	}
}


function activate_wpmailio_form() {
	jQuery('#save_settings_button').prop('disabled', true);
	jQuery('#activate_wpmailio_button').text('Please wait...').prop('disabled', true);
}

function submit_activate_wpmailio_form() {
	jQuery('#wpio_activate_wpmail_form').submit();
}

function deactivate_wpmailio_form() {
	jQuery('#save_settings_button').prop('disabled', true);
	jQuery('#deactivate_wpmailio_button').text('Please wait...').prop('disabled', true);
}

function submit_deactivate_wpmailio_form() {
	jQuery('#wpio_deactivate_wpmail_form').submit();
}

function wpio_toggle_gateway_fields() {
	var gateway = jQuery('#email_gateway_server').val();
	if (gateway === 'self-hosted') {
		jQuery('#wpio_gateway_url_row').show();
	} else {
		jQuery('#wpio_gateway_url_row').hide();
	}
	if (gateway === 'offline') {
		jQuery('.wpio-api-keys-row').hide();
	} else {
		jQuery('.wpio-api-keys-row').show();
	}
}

jQuery(document).ready(function () {
	if (jQuery('#email_gateway_server').length > 0) {
		wpio_toggle_gateway_fields();
		jQuery('#email_gateway_server').on('change', wpio_toggle_gateway_fields);
	}

	jQuery(document).on('submit', '.wpio-queue-action-form', function (e) {
		var msg = jQuery(this).attr('data-confirm');
		if (msg && !window.confirm(msg)) {
			e.preventDefault();
			return false;
		}
	});
});
