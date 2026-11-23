<?php
// URL/HTML helpers for the contact and report mail path, ported from
// official eFiction 3.5.89 (their includes/security_urls.php; GPL v2,
// same lineage). The report destination is a whitelist of stock endpoints
// with numeric ids - never an arbitrary page - and the configured archive
// URL is the only source of an absolute origin in these mails. Pure
// function definitions, like upstream's original: safe to load directly.
function ef_security_html($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, _CHARSET);
}

// The configured archive URL is the only source of an absolute origin.
function ef_security_site_base($value) {
	if(!is_string($value) || !filter_var($value, FILTER_VALIDATE_URL)
		|| !preg_match('~\Ahttps?://(?:[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?(?:/[a-z0-9._\~!$&()*+,;=@%/-]*)?\z~iD', $value)) return null;
	return rtrim($value, '/');
}

// Accept the stock report destinations, not arbitrary local actions or
// redirects.
function ef_security_report_path($value) {
	if(!is_string($value) || strlen($value) > 100) return null;
	return preg_match('~\A(?:viewstory\.php\?(?:sid|chapid)|reviews\.php\?reviewid|series\.php\?seriesid'
		.'|viewuser\.php\?uid|modules/challenges/challenges\.php\?chalid)=[0-9]{1,10}\z~D', $value) ? $value : null;
}
