# Changelog

## 1.0.1 - 2026-12-19

- Your network and your give-back time are read from the Bridge every hour, not once a day: what you change on
  the Connection page of the Bridge reaches your site within the hour, and "Read the network now" is only needed
  to see it at once. One open request an hour (your own page; no key is sent). The list of members is still read
  once a day.
- The hourly run reads the network before it looks at the bookings, so freight is taken by the network of that
  hour.
- "Our network was read" on the admin page and in `php artisan interline` shows the last reading of your own page.
- To update from 1.0.0: delete the module in Admin - Modules WITHOUT "Remove all data", then upload the new zip.
  The key, the settings and the freight stay.

## 1.0.0 - 2026-12-19

First release.

- Partner freight of the Interline Bridge on phpVMS 7 flights: claimed at the booking, delivered when the report is
  accepted, given back when the booking goes without a flight; requests the Bridge did not answer are repeated.
- Pages: Interline freight for the pilots; Interline Bridge in the admin panel with the key, the switches and a
  health check; two blocks for the flight page and the list of bookings of a theme.
- The network and the give-back time come from the Connection page of the Bridge; the code of the airline from the
  key.
- A copy of the site never talks to the Bridge.
- Remove all data gives the freight back first, then removes everything the module keeps.
- Tested on a clean phpVMS 7.0.13: the engine with a stand-in Bridge, and the whole life of the module through the
  site (install, use, switch off and on, update, remove all data, delete).
