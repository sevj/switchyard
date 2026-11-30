# Switchyard

A suite of Symfony bundles for the operations layer of an application, each installable on its own and built
to work together: Tollbooth (inbound: APIs, webhooks, files), Fluxx (workflows), Signalbox (outbound: partner
calls, mails, files), Headway (scheduler) and Flagman (alerts). The shared back office is
[switchyard-kit](https://github.com/sevj/switchyard-kit), the shared look
[switchyard-ui](https://github.com/sevj/switchyard-ui).

This repository holds:

- `docs/`: the suite's design ([docs/design/suite.md](docs/design/suite.md)), one design document per
  product, the [compatibility table](docs/compatibility.md) and the [storage conventions](docs/storage.md)
  (which products need a database, `switchyard:setup` for every product's tables);
- `demo/`: a host application with every product installed, live traffic and jobs on a timetable.
  `cd demo && docker compose up -d`, then http://localhost:8090 (its home page presents the suite);
- `.github/workflows/php-package.yml`: the CI every package calls.
