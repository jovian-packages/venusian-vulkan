# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories; fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Report it privately through GitHub: the **Report a vulnerability** button on this repository's
**Security** tab. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development; before 1.0 there is no response-time commitment.

## Security model

- A shader's SPIR-V is the caller's, handed to Vulkan as it is; Vulkan's refusal comes back as a `GpuException`.
- `upload()` and `pixels()` read the caller's memory at the address and length given, trusted as ext-vulkan trusts an address. A length and an offset are multiples of four bytes, and pixels must fit the texture at the place given.
- `read()` answers memory Vulkan allocates in a host-visible buffer, mapped while the `PixelMemory`'s owner lives.
- A place is lent as a surface create-info; the driver makes the surface on its own instance and knows it by its layer.
