> [!CAUTION]
> Be aware that the mail server is the most challenging service to deploy.
>
> Do not use this feature as a main mail server or without a redundancy system and without knowledge.

## Stalwart mail server
This container bundles the [Stalwart](https://stalw.art/) mail server and autoconfigures it for you.

> [!WARNING]
> - The mail ports 25, 143, 465, 587, 993 and 4190 are always published on all network interfaces of the host. Port 10003 (web admin) serves plain http and is published on all network interfaces of the host unless you restrict it via [`APACHE_IP_BINDING`](https://github.com/nextcloud/all-in-one/blob/main/reverse-proxy.md#3-limit-the-access-to-the-apache-container) (with the [caddy](https://github.com/nextcloud/all-in-one/tree/main/community-containers/caddy) community container, it is not published at all). Otherwise, make sure that it is not reachable from untrusted networks (note that ports published by Docker bypass host firewalls like ufw, so block it e.g. in your router or in a firewall in front of the server).
> - The fallback `admin` account is enabled by default. Create your own admin account after the first start and disable the fallback admin as described in the [container repository](https://github.com/winterrific/aio-stalwart#change-the-admin-password).
> - This container mounts the volume of the caddy community container read-only and can therefore read the TLS certificates and private keys of all domains that Caddy manages.

### Notes
Documentation is available on the container repository.
This documentation is regularly updated and is intended to be as simple and detailed as possible.
Thanks for all your feedback!

- See https://github.com/winterrific/aio-stalwart#getting-started for getting start with this container.
- See https://stalw.art/docs/faq for further faq and docs on the project
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Repository
https://github.com/winterrific/aio-stalwart

### Maintainer
https://github.com/winterrific

Created by https://github.com/docjyj
