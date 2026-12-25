/**
 * The form of one opening hours entry or one holiday, and of new ones: it loads what the address
 * names and saves in one request.
 *
 * The page provides
 * - `entryModule`: name of the module, the prefix of its routes and snippets
 * - `entryRepository`
 * - `clearForm(id)`: shows nothing yet for this entry, or an empty form without an id
 * - `loadEntry(id)`: resolves with the entry, or null when there is none
 * - `showEntry(entry)`
 *
 * and may override `saveErrorMessage(exception)`.
 */
export default {
    data() {
        return {
            salesChannels: null,
            isLoading: false,
            processSuccess: false,
            // Counts the addresses this form was opened for: answers for an earlier one are late.
            visit: 0,
            newIds: {}
        };
    },

    computed: {
        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        entryRoute() {
            return this.entryModule.replace('-', '.');
        }
    },

    watch: {
        // The router keeps the form when only the address changes, from one entry to another or to a new one.
        '$route.path'() {
            if ([`${this.entryRoute}.detail`, `${this.entryRoute}.create`].includes(this.$route.name)) {
                this.openAddress();
            }
        }
    },

    created() {
        this.openAddress();
    },

    beforeUnmount() {
        this.visit += 1;
    },

    methods: {
        async openAddress() {
            const id = this.$route.params.id ?? null;

            this.visit += 1;
            const visit = this.visit;

            this.isLoading = true;
            this.salesChannels = null;
            this.newIds = {};
            this.clearForm(id);

            try {
                const loaded = await (id
                    ? this.loadEntry(id)
                    : this.salesChannelRepository.search(new Shopware.Data.Criteria()));

                if (this.visit !== visit) {
                    return;
                }

                if (!loaded) {
                    this.leaveWithError(this.$tc(`${this.entryModule}.detail.errorNotFound`));
                    return;
                }

                if (id) {
                    this.showEntry(loaded);
                } else {
                    this.salesChannels = loaded;
                }

                this.isLoading = false;
            } catch (exception) {
                if (this.visit === visit) {
                    this.leaveWithError(exception.message);
                }
            }
        },

        leaveWithError(message) {
            this.createNotificationError({ message });
            // not push: "back" in the browser would lead to this address again
            this.$router.replace({ name: `${this.entryRoute}.list` });
        },

        /**
         * A new entry. The same key gets the same id until the form is opened again: when only the
         * answer to a save was lost, the next try writes the same entries, not a second set.
         */
        newEntry(key, fields) {
            this.newIds[key] ??= Shopware.Utils.createId();

            return Object.assign(this.entryRepository.create(Shopware.Context.api, this.newIds[key]), fields);
        },

        /**
         * Saves all entries or none. `sync()` and not `save()`: `save()` resolves when the server
         * was not reached or answered without a list of errors.
         */
        async saveEntries(entries) {
            if (entries.length === 0) {
                return;
            }

            const visit = this.visit;
            this.isLoading = true;

            try {
                await this.entryRepository.sync(entries);
            } catch (exception) {
                this.createNotificationError({
                    title: this.$tc(`${this.entryModule}.detail.errorTitle`),
                    message: this.saveErrorMessage(exception)
                });

                if (this.visit === visit) {
                    this.isLoading = false;
                }

                return;
            }

            // Another entry or page was opened while this one was saved: stay there.
            if (this.visit !== visit) {
                return;
            }

            this.isLoading = false;
            this.processSuccess = true;
            this.$router.push({ name: `${this.entryRoute}.list` });
        },

        saveErrorMessage(exception) {
            return exception.message;
        }
    }
};
