## Local AI
This container bundles [Local AI](https://localai.io/) and auto-configures it for you. It supports hardware acceleration with Vulkan.

> [!WARNING]
> Port 10078 serves plain http and is published on all network interfaces of the host unless you restrict it via [`APACHE_IP_BINDING`](https://github.com/nextcloud/all-in-one/blob/main/reverse-proxy.md#3-limit-the-access-to-the-apache-container) (with the [caddy](https://github.com/nextcloud/all-in-one/tree/main/community-containers/caddy) community container, it is not published at all). Otherwise, make sure that it is not reachable from untrusted networks (note that ports published by Docker bypass host firewalls like ufw, so block it e.g. in your router or in a firewall in front of the server). When accessing it directly, the API key is sent unencrypted.

### Notes
Documentation is available on the container repository. This documentation is regularly updated and is intended to be as simple and detailed as possible. Thanks for all your feedback!

- See https://github.com/KaeTuuN/aio-local-ai-vulkan#getting-started for getting start with this container.
- Note that Nextcloud supports only one server for AI queries, so this container cannot be used at the same time as other AI containers.
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Repository
https://github.com/KaeTuuN/aio-local-ai-vulkan

### Maintainer
https://github.com/KaeTuuN
