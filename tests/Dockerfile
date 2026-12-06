FROM php:8.3-cli-bookworm AS server
RUN apt-get update && apt-get install -y --no-install-recommends openssh-server rsync curl && \
    rm -rf /var/lib/apt/lists/* && useradd -m -s /bin/bash deploy && passwd -d deploy && \
    mkdir -p /run/sshd /home/deploy/.ssh && chmod 700 /home/deploy/.ssh
COPY tests/server.sh /usr/local/bin/start-server
ENTRYPOINT ["bash", "/usr/local/bin/start-server"]

FROM php:8.3-cli-bookworm AS controller
RUN apt-get update && apt-get install -y --no-install-recommends git openssh-client rsync unzip && \
    rm -rf /var/lib/apt/lists/*
COPY --from=node:22-bookworm-slim /usr/local/ /usr/local/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /work
