import template from './shopbite-holiday-detail.html.twig';
import { toDay, toInstant } from '../../holiday-days.js';

const { Component, Mixin } = Shopware;

Component.register('shopbite-holiday-detail', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('notification')
    ],

    data() {
        return {
            holiday: null,
            holidayId: null,
            salesChannels: null,
            salesChannel: null,
            isLoading: false,
            processSuccess: false
        };
    },

    computed: {
        holidayRepository() {
            return this.repositoryFactory.create('shopbite_holiday');
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        }
    },

    watch: {
        // The router keeps this component when only the address changes, from one holiday to another or to a new one.
        '$route.path'() {
            if (['shopbite.holiday.detail', 'shopbite.holiday.create'].includes(this.$route.name)) {
                this.createdComponent();
            }
        }
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.holiday = null;
            this.holidayId = this.$route.params.id ?? null;
            this.salesChannel = null;
            this.salesChannels = null;

            if (this.holidayId) {
                this.loadEntity();
            } else {
                this.isLoading = false;
                this.holiday = this.holidayRepository.create();
                this.salesChannelRepository.search(new Shopware.Data.Criteria()).then((result) => {
                    this.salesChannels = result;
                });
            }
        },

        loadEntity() {
            const holidayId = this.holidayId;

            this.isLoading = true;
            this.holidayRepository.get(holidayId).then((result) => {
                return this.salesChannelRepository.get(result.salesChannelId).then((salesChannel) => {
                    if (this.holidayId !== holidayId) {
                        return;
                    }

                    this.salesChannel = salesChannel;

                    // The datepickers run in UTC: show the days the holiday closes this sales channel.
                    result.start = toDay(result.start, salesChannel);
                    result.end = toDay(result.end, salesChannel);
                    this.holiday = result;
                    this.isLoading = false;
                });
            });
        },

        onSalesChannelChange(id, salesChannel) {
            this.holiday.salesChannelId = id;
            this.salesChannel = salesChannel;
        },

        /** The datepickers run in UTC: the picked day is the date part of their value. */
        pickedDay(field) {
            return this.holiday[field]?.slice(0, 10) ?? null;
        },

        /** Sets the picked days on the holiday, as the sales channel counts them. */
        setDays(holiday, salesChannel) {
            ['start', 'end'].forEach((field) => {
                const day = this.pickedDay(field);
                holiday[field] = day && toInstant(day, salesChannel);
            });

            return holiday;
        },

        /** An existing holiday belongs to one sales channel, a new one is created for each selected one. */
        holidaysToSave() {
            if (this.holidayId) {
                return [this.setDays(this.holiday, this.salesChannel)];
            }

            return this.salesChannels.map((salesChannel) => {
                const holiday = this.holidayRepository.create();
                Object.assign(holiday, this.holiday);

                holiday.salesChannelId = salesChannel.id;
                delete holiday.id;

                return this.setDays(holiday, salesChannel);
            });
        },

        onSave() {
            if (this.pickedDay('end') < this.pickedDay('start')) {
                this.createNotificationError({
                    title: this.$tc('shopbite-holiday.detail.errorTitle'),
                    message: this.$tc('shopbite-holiday.detail.errorEndBeforeStart')
                });
                return;
            }

            this.isLoading = true;

            const promises = this.holidaysToSave().map((holiday) => this.holidayRepository.save(holiday));

            if (promises.length === 0) {
                this.isLoading = false;
                return;
            }

            Promise.all(promises).then(() => {
                this.isLoading = false;
                this.processSuccess = true;
                this.$router.push({ name: 'shopbite.holiday.list' });
            }).catch((exception) => {
                this.isLoading = false;
                this.createNotificationError({
                    title: this.$tc('shopbite-holiday.detail.errorTitle'),
                    message: exception.message
                });
            });
        }
    }
});
