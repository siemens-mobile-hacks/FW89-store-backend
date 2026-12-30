FROM toolchain
USER root
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    php-cli php-xml php-mbstring php-zip && rm -r /var/lib/apt/lists/*
WORKDIR /app
COPY --from=store /app /app
USER 1000:1000
ENTRYPOINT ["php", "bin/console", "store:prepare"]
CMD ["--help"]
