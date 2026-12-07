# Test image for the Spaceship registrar (feat/spaceship-api). Not part of the upstream PR.
# The official image copies /var/www/new_version into the /var/www/html volume on start, so this only swaps the code.
FROM domainmod/domainmod@sha256:befe31d9675f1968668393b3a2e2874993a48781794e029a7dbb6d839361ad65
RUN rm -rf /var/www/new_version && mkdir /var/www/new_version
COPY . /var/www/new_version/
