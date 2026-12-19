# 0.2.1

* Updated Guzzle to 8.8.1.

# 0.2.0

* Compare a bound domain with its provider zone: the domain page links to a
  list of what the next synchronization would create, update, delete, and
  keep at the provider, without changing anything.
* The domain page says that records added or changed at the provider are
  deleted or set back by the next synchronization.
* TXT records are written to Cloudflare in quotation marks, as its dashboard
  expects. A synchronization also quotes TXT records written without them;
  their values do not change.
* A second provider record with the same value, such as a TXT value stored
  once quoted and once unquoted, is deleted.

# 0.1.1

* New extension icons.

# 0.1.0

First release.

* Connect DNS provider accounts as an administrator or reseller; credentials
  are stored encrypted. Cloudflare is the first provider, with user and
  account API tokens, verified before they are stored.
* Bind a domain to a provider zone. Every DNS change in Plesk synchronizes the
  whole zone; the provider's apex name servers stay with the provider. Binding
  asks before it deletes or changes records of a zone that already exists.
* Choose the provider in Plesk's Add Domain and Add Subscription forms.
* Import a zone that already exists at the provider into Plesk.
* Choose Cloudflare's proxy per host name.
* A retry task catches up changes that did not reach the provider. While the
  provider cannot be reached, DNS changes in Plesk do not wait for it.
* A "Server setup" page enables the custom DNS backend; the domain list warns
  while DNS changes do not reach the extension.
