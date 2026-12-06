#!/usr/bin/env bash
set -euo pipefail

install -o deploy -g deploy -m 600 /run/test-client.pub /home/deploy/.ssh/authorized_keys
install -d -m 700 /root/.ssh /srv/root-project-sites
install -m 600 /run/test-client.pub /root/.ssh/authorized_keys
chown deploy:deploy /home/deploy/.ssh
install -d -o deploy -g deploy -m 700 /home/deploy/.direct-locks
for environment in production staging qa customer-a; do
    for target in html config; do
        install -d -o deploy -g deploy "/home/deploy/sites/$environment/$target"
    done
done
install -d -o deploy -g deploy -m 700 /home/deploy/project-sites
chown -R deploy:deploy /home/deploy/sites
rm -f /etc/ssh/ssh_host_*
ssh-keygen -q -t ed25519 -N '' -f /etc/ssh/ssh_host_ed25519_key
exec /usr/sbin/sshd -D -e -h /etc/ssh/ssh_host_ed25519_key \
    -o AuthenticationMethods=publickey -o PasswordAuthentication=no \
    -o PermitRootLogin=prohibit-password -o 'AllowUsers=deploy root' -o DisableForwarding=yes
