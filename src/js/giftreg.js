// based on http://alittlecode.com/files/jQuery-Validate-Demo/

function validate_highlight(label) {
	$(label).closest('.control-group').addClass('error');
}

function validate_success(label) {
	$(label).addClass('valid').closest('.control-group').removeClass('error');
}

// Links marked data-method="post" change data, so instead of following them
// with a GET (which the server rejects) we submit their query parameters as a
// POST form carrying the page's CSRF token (from <meta name="csrf-token">).
// This is a delegated handler, so it runs after any per-link click handler
// (e.g. a confirm() dialog) and respects it cancelling the click.
$(document).on('click', 'a[data-method="post"]', function (event) {
	if (event.isDefaultPrevented()) {
		return;
	}
	event.preventDefault();

	var url = new URL(this.href, window.location.href);
	var form = $('<form method="post"></form>').attr('action', url.pathname);
	url.searchParams.forEach(function (value, name) {
		form.append($('<input type="hidden">').attr('name', name).val(value));
	});
	form.append($('<input type="hidden" name="csrf_token">').val($('meta[name="csrf-token"]').attr('content')));
	form.appendTo('body').trigger('submit');
});
