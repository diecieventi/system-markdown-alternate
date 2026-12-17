# Runs inside the wp-cli container. Local, throwaway credentials: this site
# exists only inside the lab's internal Docker network.
set -eu
wp core install --url=http://127.0.0.1:18095 --title="Cache lab" --admin_user=lab --admin_password=lab-local-only --admin_email=lab@example.org --skip-email
wp plugin activate system-markdown-alternate
wp rewrite structure "/%postname%/" --hard
wp option update sysmda_supported_post_types '["page"]' --format=json
wp option update sysmda_md_hits_enabled 1
for name in healthy masked guardonly split off mixed deflated brotli zstandard runcloud uncached late loginpage quoted headers reused broken; do
 wp post create --post_type=page --post_title="$name" --post_name="$name" --post_content="Diagnostic sample $name" --post_status=publish --porcelain >/dev/null
done
wp plugin list --status=active --fields=name,version
