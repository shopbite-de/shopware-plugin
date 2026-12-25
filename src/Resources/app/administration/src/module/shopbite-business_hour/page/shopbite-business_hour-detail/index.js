import template from './shopbite-business_hour-detail.html.twig';

const { Component, Mixin } = Shopware;

Component.register('shopbite-business_hour-detail', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('notification')
    ],

    data() {
        return {
            businessHour: null,
            businessHourId: null,
            salesChannels: null,
            selectedDays: [],
            isLoading: false,
            processSuccess: false
        };
    },

    computed: {
        businessHourRepository() {
            return this.repositoryFactory.create('shopbite_business_hour');
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        days() {
            return [
                { value: 1, label: this.$tc('shopbite-business_hour.days.monday') },
                { value: 2, label: this.$tc('shopbite-business_hour.days.tuesday') },
                { value: 3, label: this.$tc('shopbite-business_hour.days.wednesday') },
                { value: 4, label: this.$tc('shopbite-business_hour.days.thursday') },
                { value: 5, label: this.$tc('shopbite-business_hour.days.friday') },
                { value: 6, label: this.$tc('shopbite-business_hour.days.saturday') },
                { value: 7, label: this.$tc('shopbite-business_hour.days.sunday') }
            ];
        }
    },

    watch: {
        // The router keeps this component when only the address changes, from one entry to another or to a new one.
        '$route.path'() {
            if (['shopbite.business_hour.detail', 'shopbite.business_hour.create'].includes(this.$route.name)) {
                this.createdComponent();
            }
        }
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.businessHour = null;
            this.businessHourId = this.$route.params.id ?? null;
            this.salesChannels = null;
            this.selectedDays = [];

            if (this.businessHourId) {
                this.loadEntity();
            } else {
                this.isLoading = false;
                this.businessHour = this.businessHourRepository.create();
                this.selectedDays = this.days.map(day => day.value);
                this.salesChannelRepository.search(new Shopware.Data.Criteria()).then((result) => {
                    this.salesChannels = result;
                });
            }
        },

        loadEntity() {
            const businessHourId = this.businessHourId;

            this.isLoading = true;
            this.businessHourRepository.get(businessHourId).then((result) => {
                if (this.businessHourId !== businessHourId) {
                    return;
                }

                this.businessHour = result;
                this.isLoading = false;
            });
        },

        /** The time picker knows no 24:00: it shows 00:00, and reports that when it closes without a change. */
        onClosingTimeChange(time) {
            if (time === '00:00' && this.businessHour.closingTime === '24:00') {
                return;
            }

            this.businessHour.closingTime = time;
        },

        /** An existing entry is one day of one sales channel, a new one is created for each selected day and sales channel. */
        businessHoursToSave() {
            if (this.businessHourId) {
                return [this.businessHour];
            }

            return this.salesChannels.flatMap((salesChannel) => this.selectedDays.map((day) => {
                const businessHour = this.businessHourRepository.create();
                Object.assign(businessHour, this.businessHour);

                businessHour.salesChannelId = salesChannel.id;
                businessHour.dayOfWeek = day;
                delete businessHour.id;

                return businessHour;
            }));
        },

        onSave() {
            this.isLoading = true;

            const promises = this.businessHoursToSave().map((businessHour) => this.businessHourRepository.save(businessHour));

            if (promises.length === 0) {
                this.isLoading = false;
                return;
            }

            Promise.all(promises).then(() => {
                this.isLoading = false;
                this.processSuccess = true;
                this.$router.push({ name: 'shopbite.business_hour.list' });
            }).catch((exception) => {
                this.isLoading = false;
                this.createNotificationError({
                    title: this.$tc('shopbite-business_hour.detail.errorTitle'),
                    message: exception.message
                });
            });
        }
    }
});
