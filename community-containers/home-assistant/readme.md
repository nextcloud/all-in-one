## Home Assistant
This container bundles [Home Assistant](https://www.home-assistant.io/) and auto-configures it for you.

> [!WARNING]
> - This container uses the host network, so Home Assistant listens on port 8123 (plain http) and on all other ports it uses on all network interfaces of the host. `APACHE_IP_BINDING` has no effect on it. Make sure that these ports are not reachable from untrusted networks.
> - Until the onboarding is completed, everyone who can reach port 8123 can create the Home Assistant owner account. Complete the onboarding immediately after the first start.

### Notes
- This container should only be run in home networks since Home Assistant is designed for local home automation.
- After adding and starting the container, you can visit `http://ip.address.of.this.server:8123` in order to set up your Home Assistant instance.
- The data of Home Assistant will be automatically included in AIOs backup solution!
- In order to access your Home Assistant outside the local network, you have to set up your own reverse proxy. You can set up a reverse proxy following [these instructions](https://github.com/nextcloud/all-in-one/blob/main/reverse-proxy.md).
- And to allow the traffic from the reverse proxy to be accepted by Home Assistant, follow [these instructions](https://www.home-assistant.io/integrations/http/#reverse-proxies) from the Home Assistant documentation. 
- Or, to use the Caddy with geoblocking community container, follow the following instruction to add your own Caddyfile, to use it for Home Assistant: https://github.com/nextcloud/all-in-one/tree/main/community-containers/caddy#custom-configuration
- See https://github.com/nextcloud/all-in-one/tree/main/community-containers#community-containers how to add it to the AIO stack

### Repository
https://github.com/home-assistant/core

### Maintainer
https://github.com/szaimen
