#PHP is built in a separate image from PM, so that we don't need to rebuild the entire Dockerfile whenever one src file changes
FROM ubuntu:24.04 AS build-php
ARG PHP_BINARY_URL="https://github.com/pmmp/PHP-Binaries/releases/download/pm5-php-8.4-latest/PHP-8.4-Linux-x86_64-PM5.tar.gz"

RUN apt-get update && apt-get install --no-install-recommends -y curl ca-certificates build-essential autoconf automake libtool bison re2c cmake ninja-build git pkg-config patchelf perl xz-utils

WORKDIR /opt/pocketmine
RUN curl -fsSL "${PHP_BINARY_URL}" -o php.tar.gz && tar -xzf php.tar.gz && rm php.tar.gz
RUN EXTENSION_DIR=$(find /opt/pocketmine/bin/php7/lib/php/extensions -type d -name '*zts*' | head -n 1) \
	&& test -n "${EXTENSION_DIR}" \
	&& sed -i '/^extension_dir[[:space:]]*=/d' bin/php7/bin/php.ini \
	&& printf '\nextension_dir=%s\n' "${EXTENSION_DIR}" >> bin/php7/bin/php.ini
ENV PATH="/opt/pocketmine/bin/php7/bin:${PATH}"

COPY ./build/install-rtc.sh ./build/package-linux-runtime.sh /opt/pocketmine/build/
RUN bash build/install-rtc.sh /opt/pocketmine/native
RUN bash build/package-linux-runtime.sh /opt/pocketmine/bin/php7 /opt/pocketmine/native /opt/pocketmine/runtime \
	&& mkdir /opt/runtime \
	&& tar -xzf runtime/amber-php-linux-x86_64-staging.tar.gz -C /opt/runtime

FROM ubuntu:24.04 AS build-pocketmine
ARG GIT_HASH=""
RUN test ! -z ${GIT_HASH} || (echo "Missing build-arg GIT_HASH" && false)

RUN apt-get update && apt-get install --no-install-recommends -y curl ca-certificates git unzip 7zip
RUN mkdir /opt/pocketmine
COPY --from=build-php /opt/runtime/bin /opt/pocketmine/bin
ENV PATH="/opt/pocketmine/bin/php7/bin:${PATH}"
RUN php --ri rtc
RUN curl -L https://getcomposer.org/installer | php
RUN mv composer.phar /usr/bin/composer

COPY ./build/server-phar.php ./build/server-phar-stub.php ./build/BuildMetadataResolver.php /opt/pocketmine/repo/build/
COPY ./resources /opt/pocketmine/repo/resources
COPY ./src /opt/pocketmine/repo/src
COPY ./generated /opt/pocketmine/repo/generated
COPY ./composer.json ./composer.lock /opt/pocketmine/repo/

WORKDIR /opt/pocketmine/repo
RUN composer install --classmap-authoritative --no-dev --prefer-dist
RUN php vendor/vapebw/bedrock-data/.minify_json.php
#Without a release tag, the server is built as a development build
ARG GIT_TAG=""
RUN php -dphar.readonly=0 ./build/server-phar.php --git ${GIT_HASH} ${GIT_TAG:+--tag "${GIT_TAG}"}
# Just to make sure the build script didn't false-positive-exit
RUN test -f /opt/pocketmine/repo/PocketMine-MP.phar

FROM ubuntu:24.04
LABEL org.opencontainers.image.source="https://github.com/Amber-PM/Amber"

RUN apt-get update && apt-get install --no-install-recommends -y ca-certificates wget

#Ubuntu 24.04 comes with a user which has the same ID
RUN userdel -r ubuntu
RUN groupadd -g 1000 pocketmine
RUN useradd -r --no-create-home -u 1000 -g pocketmine pocketmine

WORKDIR /opt/pocketmine
COPY --from=build-php /opt/runtime/bin /opt/pocketmine/bin
ENV PATH="/opt/pocketmine/bin/php7/bin:${PATH}"
RUN php --ri rtc
COPY --from=build-pocketmine /opt/pocketmine/repo/PocketMine-MP.phar PocketMine-MP.phar
ADD ./docker/start.sh /usr/bin/start-pocketmine

RUN mkdir /plugins /data
RUN chown 1000:1000 /plugins /data . -R

USER pocketmine

ENV TERM=xterm

EXPOSE 19132/tcp
EXPOSE 19132/udp
EXPOSE 19133/udp
EXPOSE 20000-20127/udp

VOLUME ["/data", "/plugins"]

CMD ["start-pocketmine"]
