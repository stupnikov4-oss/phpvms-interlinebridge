# Changelog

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
