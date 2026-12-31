# Licensed plugins absent from git are copied from this digest-pinned production image.
FROM 850335719356.dkr.ecr.us-east-2.amazonaws.com/hectv-wp-production@sha256:f98c0f2a44c43bfd28cee60a20a56e6796c42d2f77ab04ddb5078c9156f68054 AS legacy-plugins

# Paid Advanced Ads add-ons, kept out of git. Replace <digest> with the pushed image digest.
FROM 850335719356.dkr.ecr.us-east-2.amazonaws.com/hectv-wp-production@sha256:<digest> AS ads-private

# Match the modern WPGraphQL version exercised by the staging harness. The
# reviewed legacy image above contains WPGraphQL 0.4.0, which throws internal
# resolver errors on PHP 8.2 for taxonomy, category, and nested-menu queries.
FROM debian:bookworm-slim@sha256:abd67ffcfa541b485a3dff59865ab629aa048a6c613e639d36e7456b0b229241 AS wpgraphql
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates unzip \
    && rm -rf /var/lib/apt/lists/*
ADD --checksum=sha256:57746329270f71ca76cc89ddec37a50e15df9f8ab39c7717b133aac358c996bc \
    https://downloads.wordpress.org/plugin/wp-graphql.2.18.0.zip /tmp/wp-graphql.zip
RUN unzip -q /tmp/wp-graphql.zip -d /opt/plugins
ADD --checksum=sha256:972695d26492c1d46dbb7bd16821880099dc92899bd4c18bcffc7f647921ff1e \
    https://downloads.wordpress.org/plugin/advanced-ads.2.0.31.zip /tmp/advanced-ads.zip
RUN unzip -q /tmp/advanced-ads.zip -d /opt/plugins

# Paid add-ons come from a private image. <digest> stays blank until the approved push.
FROM 850335719356.dkr.ecr.us-east-2.amazonaws.com/hectv-wp-production@sha256:<digest> AS ads-private
ADD --checksum=sha256:972695d26492c1d46dbb7bd16821880099dc92899bd4c18bcffc7f647921ff1e \
    https://downloads.wordpress.org/plugin/advanced-ads.2.0.31.zip /tmp/advanced-ads.zip
RUN unzip -q /tmp/advanced-ads.zip -d /opt/plugins

FROM wordpress:php8.2-apache@sha256:680df6fd52a1ec7948deb6ca5fa57f1bca0d5d062396ffd0c57b8b4f24adc23f

ARG APP_REVISION=unknown

RUN rm -rf /var/www/html/* \
    && cp -a /usr/src/wordpress/. /var/www/html/ \
    && a2enmod headers rewrite

COPY wp-content /var/www/html/wp-content
COPY vendor /var/www/html/vendor
COPY --from=legacy-plugins /var/www/html/wp-content/plugins/advanced-cron-manager /var/www/html/wp-content/plugins/advanced-cron-manager
COPY --from=legacy-plugins /var/www/html/wp-content/plugins/classic-editor /var/www/html/wp-content/plugins/classic-editor
COPY --from=legacy-plugins /var/www/html/wp-content/plugins/wp-graphiql /var/www/html/wp-content/plugins/wp-graphiql
COPY --from=wpgraphql /opt/plugins/wp-graphql /var/www/html/wp-content/plugins/wp-graphql
COPY --from=wpgraphql /opt/plugins/advanced-ads /var/www/html/wp-content/plugins/advanced-ads
COPY --from=ads-private /plugins/advanced-ads-pro /var/www/html/wp-content/plugins/advanced-ads-pro
COPY --from=ads-private /plugins/advanced-ads-tracking /var/www/html/wp-content/plugins/advanced-ads-tracking
RUN for p in advanced-ads advanced-ads-pro advanced-ads-tracking; do ls /var/www/html/wp-content/plugins/$p/*.php >/dev/null || exit 1; done
COPY --from=legacy-plugins /var/www/html/wp-content/plugins/zapier /var/www/html/wp-content/plugins/zapier
COPY --from=wpgraphql /opt/plugins/advanced-ads /var/www/html/wp-content/plugins/advanced-ads
COPY --from=ads-private /plugins/advanced-ads-pro /var/www/html/wp-content/plugins/advanced-ads-pro
COPY --from=ads-private /plugins/advanced-ads-tracking /var/www/html/wp-content/plugins/advanced-ads-tracking
RUN for p in advanced-ads advanced-ads-pro advanced-ads-tracking; do \
      test -d "/var/www/html/wp-content/plugins/$p" || exit 1; done
# This owned compatibility layer replaces legacy wp-graphql-acf. Copying both
# lets the legacy plugin overwrite Post.postDetails with an incomplete type.
COPY staging-harness/mu-plugins/hectv-graphql-compat.php /var/www/html/wp-content/mu-plugins/hectv-graphql-compat.php
COPY wp-config.php .htaccess /var/www/html/
COPY deploy/container/php.ini /usr/local/etc/php/conf.d/hectv.ini
COPY deploy/container/entrypoint.sh /usr/local/bin/hectv-entrypoint
COPY deploy/container/healthz /var/www/html/healthz
COPY deploy/container/readyz.php /var/www/html/readyz.php

RUN chmod 0755 /usr/local/bin/hectv-entrypoint \
    && mkdir -p /var/www/html/wp-content/uploads \
    && chown -R www-data:www-data /var/www/html/wp-content

LABEL org.opencontainers.image.revision="${APP_REVISION}"

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
  CMD curl --fail --silent http://127.0.0.1/healthz >/dev/null || exit 1

ENTRYPOINT ["hectv-entrypoint"]
CMD ["apache2-foreground"]
