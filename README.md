<p align="center">
  <a href="https://github.com/HolgerHatGarKeineNode/einundzwanzig-portal-rust">
    <img alt="ARCHIVED. The live portal is einundzwanzig-portal-rust" src="https://img.shields.io/badge/ARCHIVED-live%20portal%20is%20einundzwanzig--portal--rust-critical?style=for-the-badge&labelColor=111111">
  </a>
</p>

<h1 align="center">ARCHIVIERT</h1>

<h2 align="center">Die Live-Version ist <a href="https://github.com/HolgerHatGarKeineNode/einundzwanzig-portal-rust">einundzwanzig-portal-rust</a></h2>

<h2 align="center">The live version is <a href="https://github.com/HolgerHatGarKeineNode/einundzwanzig-portal-rust">einundzwanzig-portal-rust</a></h2>

<p align="center"><a href="https://portal.einundzwanzig.space"><strong>portal.einundzwanzig.space</strong></a> läuft auf der Rust-Neufassung, nicht auf diesem PHP/Laravel-Repository.<br>
That site runs on the Rust rewrite, not on this PHP/Laravel repository.</p>

> [!CAUTION]
> **Nicht das Live-Portal. / Not the live portal.**
>
> Dieses PHP/Laravel-Repository ist archiviert. Der laufende Code ist die Rust-Neufassung oben.
>
> This PHP/Laravel repository is archived. The running code is the Rust rewrite linked above.

---

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

## Einundzwanzig Portal

### Hosted:

- de-DE: [https://portal.einundzwanzig.space/de/meetups](https://portal.einundzwanzig.space/de/meetups)
- de-AT: [https://portal.einundzwanzig.space/at/meetups](https://portal.einundzwanzig.space/at/meetups)
- de-CH: [https://portal.einundzwanzig.space/ch/meetups](https://portal.einundzwanzig.space/ch/meetups)
- pl-PL: [https://portal.dwadziesciajeden.pl/pl/meetups](https://portal.dwadziesciajeden.pl/pl/meetups)
- hu-HU: [https://portal.huszonegy.world/hu/meetups](https://portal.huszonegy.world/hu/meetups)

### Host your national domain?

To add your national domain, you need to create a CNAME record pointing to `portal.einundzwanzig.space`.

Here's how:

1. Add a subdomain like `portal.yourdomain.tld`
2. Create a CNAME record pointing to `portal.einundzwanzig.space`

DNS provider CNAME settings:

Type: `CNAME`
Name/Host/Alias: `portal`
Target/Value/Destination: `portal.einundzwanzig.space`

After setting up your CNAME, please notify the repository owner to refresh SSL certificates to include your domain.

## Contributing and Proposals

Issues, feature requests and pull requests are handled on GitHub:

- Issues: [github.com/HolgerHatGarKeineNode/einundzwanzig-app/issues](https://github.com/HolgerHatGarKeineNode/einundzwanzig-app/issues)
- Pull requests: [github.com/HolgerHatGarKeineNode/einundzwanzig-app/pulls](https://github.com/HolgerHatGarKeineNode/einundzwanzig-app/pulls)

Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.

## Development

### Prerequisites

- PHP 8.4+
- PostgreSQL (running locally or as a container)
- Redis (running locally or as a container)
- Node.js (npm)

### Installation

```cp .env.example .env```

```composer install```
*(you need a valid Flux Pro license or send a message to [Nostr - The Ben](http://njump.me/npub1pt0kw36ue3w2g4haxq3wgm6a2fhtptmzsjlc2j2vphtcgle72qesgpjyc6))*

### Migrate and seed the database

```php artisan migrate:fresh --seed```

### Laravel storage link

```php artisan storage:link```

#### Install node dependencies

```npm install```

#### Start development environment

```composer run dev```

This starts the PHP dev server, queue worker, Pail log viewer, and Vite concurrently.

#### Update dependencies

```npm update```

## Security Vulnerabilities

Please do **not** open a public issue for security problems. Report them privately via
[GitHub Security Advisories](https://github.com/HolgerHatGarKeineNode/einundzwanzig-app/security/advisories/new).
See [SECURITY.md](SECURITY.md) for details. All security vulnerabilities will be promptly addressed.

## License

Open-sourced software licensed under the [MIT license](LICENSE).
