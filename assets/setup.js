/**
 * Copy only the field explicitly selected by the administrator.
 *
 * @package WPAgentReadiness
 */
( () => {
	'use strict';

	const panel = document.getElementById( 'wpar-setup' );
	if ( ! panel ) {
		return;
	}

	/**
	 * Fall back to the native selection when clipboard access is unavailable.
	 *
	 * @param {HTMLButtonElement} button Button controlling a read-only text area.
	 * @return {void}
	 */
	function connect( button ) {
		const field = document.getElementById( button.getAttribute( 'aria-controls' ) );
		const feedback = button.parentElement.querySelector( '.wpar-feedback' );
		if ( ! field?.readOnly || ! panel.contains( field ) || ! feedback ) {
			return;
		}
		button.hidden = false;
		button.addEventListener( 'click', async () => {
			feedback.textContent = '';
			try {
				await navigator.clipboard.writeText( field.value );
				feedback.textContent = panel.dataset.copied;
			} catch {
				field.focus();
				field.select();
				feedback.textContent = panel.dataset.manual;
			}
		} );
	}

	panel.querySelectorAll( '.wpar-snippet button[aria-controls]' ).forEach( connect );
} )();
