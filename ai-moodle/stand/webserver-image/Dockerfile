# Образ Moodle для стенда с local_aiagent: graphviz рисует схемы в документах агента,
# gnuplot строит графики, шрифты DejaVu дают кириллицу на рисунках.
ARG PHP_VERSION=8.3
FROM moodlehq/moodle-php-apache:${PHP_VERSION}
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends graphviz gnuplot-nox fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*
