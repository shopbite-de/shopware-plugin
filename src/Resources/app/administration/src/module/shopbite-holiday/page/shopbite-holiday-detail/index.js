import template from './shopbite-holiday-detail.html.twig';
import entryForm from '../../../../mixin/entry-form.js';
import { toDay, toInstant } from '../../holiday-days.js';

const { Component, Mixin } = Shopware;

Component.register('shopbite-holiday-detail', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('notification'),
        entryForm
    ],

    data() {
        return {
            holiday: null,
            holidayId: null,
            salesChannel: null
        };
    },

    computed: {
        entryModule() {
            return 'shopbite-holiday';
        },

        entryRepository() {
            return this.repositoryFactory.create('shopbite_holiday');
        }
    },

    methods: {
        clearForm(id) {
            this.holidayId = id;
            this.holiday = id ? null : this.entryRepository.create();
            this.salesChannel = null;
        },

        async loadEntry(id) {
            const holiday = await this.entryRepository.get(id);

            return holiday && { holiday, salesChannel: await this.salesChannelRepository.get(holiday.salesChannelId) };
        },

        showEntry({ holiday, salesChannel }) {
            this.salesChannel = salesChannel;

            // The datepickers run in UTC: show the days the holiday closes this sales channel.
            holiday.start = toDay(holiday.start, salesChannel);
            holiday.end = toDay(holiday.end, salesChannel);
            this.holiday = holiday;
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
                return this.setDays(this.newEntry(salesChannel.id, { salesChannelId: salesChannel.id }), salesChannel);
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

            this.saveEntries(this.holidaysToSave());
        },

        /** The server compares the days once more, with the ones stored by then. */
        saveErrorMessage(exception) {
            const refused = exception.response?.data?.errors?.some(({ code }) => code === 'SHOPBITE__HOLIDAY_ENDS_BEFORE_START');

            return refused ? this.$tc('shopbite-holiday.detail.errorEndBeforeStart') : exception.message;
        }
    }
});
