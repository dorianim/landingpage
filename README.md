<h1 align="center">
    Landingpage
</h1>

<p align="center">
    <a href="https://github.com/dorianim/landingpage/releases/latest">
        <img src="https://img.shields.io/github/v/release/dorianim/landingpage?logo=github&logoColor=white" alt="GitHub release"/>
    </a>
    <a href="https://www.gnu.org/licenses/agpl-3.0">
        <img src="https://img.shields.io/badge/License-AGPL%20v3-blue.svg" />
    </a>
    <a href="https://github.com/dorianim/landingpage/actions/workflows/release.yml">
        <img src="https://github.com/dorianim/landingpage/actions/workflows/release.yml/badge.svg" alt="Badge release image" />
    </a>
    <a href="https://hub.docker.com/r/dorianim/landingpage">
        <img src="https://img.shields.io/docker/pulls/dorianim/landingpage.svg" alt="Docker pulls" />
    </a>
</p>

A landingpage for users with some links and options to change their ldap password and email.
This can be used at organizations where many services are used (Rocket.Chat, Nextcloud, ...) to provide users with a nice looking overview.
The application has been purpose-built for a fairly simple use-case. Due to limited time, I don't have much of a desire to widen the scope.

## Features

- Give users an overview of all your services
- Categorize your services
- Publish Markdown pages with optional menu entries and LDAP group restrictions
- Let users change their password
- Force users to change their password if they are still using the default password
- Let users change their email
- Force users to change their email if they are still using the default email
- Let users generate Jitsi links (can be restricted to certain LDAP groups)
- Authenticate users through Traefik forward authentication

# Installation

The official installation method is using Docker:

1. Create a folder for installation:
   ```bash
   mkdir /opt/landingpage && cd /opt/landingpage
   ```
2. Create the file docker-compose.yml with this content:
   ```yaml
   version: "3.7"
   services:
     landingpage:
       image: dorianim/landingpage
       restart: always
       ports:
         - "5080:80"
       volumes:
         - ./data:/data
   ```
3. Adjust the port (default `5080`) to your needs
4. Start the landingpage:
   ```bash
   docker-compose up -d
   ```
5. Done! You can reach your landingpage on `localhost:5080`
6. Adjust you `config.yaml` in `/opt/landingpage/data/config.yaml`
7. [OPTIONAL] To setup ssl/https, please use a reverse proxy like nginx

# Traefik Forward Authentication

The landingpage can trust the identity headers from [simple-traefik-forwardauth](https://github.com/dorianim/simple-traefik-forwardauth). Keep a working LDAP configuration with `ldap.enable: true`, then enable forward authentication in `/data/config.yaml`:

```yaml
forwardAuth:
  enable: true
```

Attach a Traefik forward-auth middleware to the landingpage router and forward only the username header returned by the provider:

```yaml
traefik.http.middlewares.landingpage-auth.forwardauth.address: http://simple-traefik-forwardauth:3759
traefik.http.middlewares.landingpage-auth.forwardauth.authResponseHeaders: x-forwarded-username
traefik.http.routers.landingpage.middlewares: landingpage-auth
```

The provider must share a Docker network with Traefik and use its documented `SECRET_KEY`, `OIDC_ISSUER_URL`, `OIDC_CLIENT_ID`, and `OIDC_CLIENT_SECRET` settings. Forward authentication requires LDAP and cannot be enabled by itself. The app uses `x-forwarded-username` to find exactly one account using the configured LDAP `userFilter` and `usernameField`; missing or unmatched accounts are denied. LDAP supplies the display name, email, first-password status, and `memberOf` groups. Use LDAP group names in `limitToGroups`; matching is case-insensitive.

The app's local login and logout controls are disabled in forward-auth mode. LDAP-backed password and email management remain available. Route all app traffic through this middleware and avoid exposing the container directly, since the app trusts the forwarded username.

# Custom pages

Create a Markdown file in `data/pages/` and register it in `data/config.yaml`. For example, this entry serves `data/pages/getting-started.md` at `/pages/getting-started`.

```yaml
pages:
  Getting Started:
    showInMenu: true
    limitToGroups: [Staff, Editors]
```

The page title determines the filename and URL. Letters become lowercase and spaces become hyphens. Refresh the page to see edits.

- Omit `showInMenu` to hide the menu entry while keeping the URL accessible.
- Pages follow the links overview permissions. With LDAP enabled, `limitToGroups` restricts the menu entry and URL to members of any listed group. Omit it for no additional restriction.

# Updating

To update, just go to your installation folder and pull

```bash
cd /opt/landingpage
docker-compose pull
docker-compose down && docker-compose up -d
```

# Troubleshooting

For troubleshooting, take a look at the logs:

```bash
cd /opt/landingpage
docker-compose logs -f
```

# Using LDAP over startTLS or SSl

For encrypted connections, there are two options:

1. Use SSL:

- your host will have to look like this: `ldaps://<host>:636`
- you will have to set useTls to false!

2. Use startTLS:

- your host will have to look like this: `ldap://<host>:389`
- you will have to set useTls to true!

In both cases your connection will be encrypted, and it will fail when there are certificate errors.  
By the way: You can get your SSL certificate by running:  
`echo -n | openssl s_client -connect <host>:636 | sed -ne '/-BEGIN CERTIFICATE-/,/-END CERTIFICATE-/p' > ldapserver.pem`

# Screenshots

<table align="center">
    <tr>
        <td align="center">
            <a href="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/landingpage.png">
                <img src="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/landingpage.png" alt="Screenshot landingpage" width="500px" />
            </a>
        </td>
        <td align="center">
            <a href="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/login.png">
                <img src="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/login.png" alt="Screenshot login (LDAP)" width="500px" />
            </a>
        </td>
    </tr>
    <tr>
        <td align="center">
            <a href="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/changePassword.png">
                <img src="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/changePassword.png" alt="Screenshot change password (LDAP)" width="500px" />
            </a>
        </td>
        <td align="center">
            <a href="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/changeEmail.png">
                <img src="https://raw.githubusercontent.com/dorianim/landingpage/main/.github/media/changeEmail.png" alt="Screenshot change email (LDAP)" width="500px" />
            </a>
        </td>
    </tr>
</table>
