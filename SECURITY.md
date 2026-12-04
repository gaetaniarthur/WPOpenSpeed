# Security

## Design

- No public route: no REST route, no `wp_ajax_nopriv_*`, no `admin-ajax` action. Panel actions go through
  `admin-post.php` with a nonce and require `manage_options`.
- No download and nothing written to the web root: the page cache is nginx's `fastcgi_cache`; PHP only writes a
  request file in `wp-content/uploads/wp-openspeed/`, which nginx denies (and `.htaccess` denies on Apache).
- The refresh secret is compared by nginx (a `map`), is stripped before PHP (`fastcgi_param HTTP_X_OPENSPEED_REFRESH ""`),
  and is never passed on a command line by the preload job.
- Every HTML optimization falls back to the original page on any error.

## Reporting a vulnerability

Please use GitHub's private vulnerability reporting ("Security" tab, "Report a vulnerability") and do not open a public
issue. Include the version, a description and the steps to reproduce.
