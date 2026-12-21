fetch() {
  local file=".local/downloads/$1" url="$2" sha="$3"
  if [[ ! -s "$file" ]]; then
    curl -fsSL --retry 2 "$url" -o "$file.part"
    mv "$file.part" "$file"
  fi
  echo "$sha  $file" | sha256sum -c -
}
fetch wp.zip https://wordpress.org/wordpress-7.1.5.zip cd44160a3fcce179fe170331132fcfc05e84e2f9284e2aad38df2aea6edaeab1
fetch wc.zip https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip 1502600c738840f7f9ebfa2f11e1aaff087221a5fc5a2006c51be2d874ae2a09
fetch sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.3.1.3.zip f6ce35e8419d0b9326221a907627d905e25c2a5ba2afc86492811f14c851efe0
fetch wp.phar https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar 9fa301a5a49818abc77f5a0c70656978487cefc53150c1abc3ac2562d733a161

# The caller supplies an isolated WordPress tree and a database outside the web root.
mkdir -p "$store"
if [[ ! -f "$store/wp-load.php" ]]; then
    unzip -q .local/downloads/wp.zip -d "$(dirname "$store")"
fi
plugins="$store/wp-content/plugins"
[[ -f "$plugins/woocommerce/woocommerce.php" ]] || unzip -q .local/downloads/wc.zip -d "$plugins"
[[ -f "$plugins/sqlite-database-integration/db.copy" ]] || unzip -q .local/downloads/sqlite.zip -d "$plugins"
cp "$plugins/sqlite-database-integration/db.copy" "$store/wp-content/db.php"
wp=(php .local/downloads/wp.phar --path="$store" --allow-root)
if [[ ! -f "$store/wp-config.php" ]]; then
    {
        php -r 'foreach (["AUTH","SECURE_AUTH","LOGGED_IN","NONCE"] as $key) {
            foreach (["KEY","SALT"] as $type) {
                printf("define(\"%s_%s\", \"%s\");\n", $key, $type, bin2hex(random_bytes(40)));
            }
        }'
        cat <<PHP
define('DB_PATH', '$database');
define('WP_ENVIRONMENT_TYPE', 'local');
define('DISALLOW_FILE_EDIT', true);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_ACCESSIBLE_HOSTS', 'connector,demo-cloudprint');
PHP
    } | "${wp[@]}" config create --dbname=wordpress --dbuser=local --skip-check --skip-salts --extra-php
fi
