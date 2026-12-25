import template from './shopbite-business_hour-detail.html.twig';
import entryForm from '../../../../mixin/entry-form.js';

const { Component, Mixin } = Shopware;

Component.register('shopbite-business_hour-detail', {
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
            businessHour: null,
            businessHourId: null,
            selectedDays: []
        };
    },

    computed: {
        entryModule() {
            return 'shopbite-business_hour';
        },

        entryRepository() {
            return this.repositoryFactory.create('shopbite_business_hour');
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

    methods: {
        clearForm(id) {
            this.businessHourId = id;
            this.businessHour = id ? null : this.entryRepository.create();
            this.selectedDays = this.days.map((day) => day.value);
        },

        loadEntry(id) {
            return this.entryRepository.get(id);
        },

        showEntry(businessHour) {
            this.businessHour = businessHour;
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

            const { openingTime, closingTime } = this.businessHour;

            return this.salesChannels.flatMap(({ id: salesChannelId }) => this.selectedDays.map((dayOfWeek) => {
                return this.newEntry(`${salesChannelId}-${dayOfWeek}`, { salesChannelId, dayOfWeek, openingTime, closingTime });
            }));
        },

        onSave() {
            return this.saveEntries(this.businessHoursToSave());
        }
    }
});
