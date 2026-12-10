document.addEventListener('submit', (event) => {
	const form = event.target;

	if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !form.hasAttribute('data-cs-submit-once')) {
		return;
	}

	const button = form.querySelector('button[type="submit"]');

	if (!button) {
		return;
	}

	if (button.disabled) {
		event.preventDefault();
		return;
	}

	button.disabled = true;
});

document.addEventListener('DOMContentLoaded', () => {
	const focusEditor = () => {
		const panel = document.getElementById(window.location.hash.slice(1));

		if (panel && panel.hasAttribute('data-cs-editor')) {
			panel.querySelector('input:not([type="hidden"])')?.focus({ preventScroll: true });
		}
	};

	window.addEventListener('hashchange', focusEditor);
	focusEditor();
});
