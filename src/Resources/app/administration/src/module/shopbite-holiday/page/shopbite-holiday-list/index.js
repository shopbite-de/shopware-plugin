import template from './shopbite-holiday-list.html.twig';
import { shopTimeZone } from '../../holiday-days.js';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

Component.register('shopbite-holiday-list', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('listing')
    ],

    data() {
        return {
            holidays: null,
            isLoading: true,
            sortBy: 'start',
            sortDirection: 'ASC'
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle()
        };
    },

    computed: {
        holidayRepository() {
            return this.repositoryFactory.create('shopbite_holiday');
        },

        columns() {
            return [{
                property: 'start',
                label: 'shopbite-holiday.list.columnStart',
                routerLink: 'shopbite.holiday.detail',
                allowResize: true,
                primary: true
            }, {
                property: 'end',
                label: 'shopbite-holiday.list.columnEnd',
                allowResize: true
            }, {
                property: 'salesChannel.name',
                label: 'shopbite-holiday.list.columnSalesChannel',
                allowResize: true
            }];
        },

        holidayCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            criteria.setTerm(this.term);
            criteria.addSorting(Criteria.sort(this.sortBy, this.sortDirection));
            criteria.addAssociation('salesChannel');

            return criteria;
        }
    },

    methods: {
        getList() {
            this.isLoading = true;

            return this.holidayRepository.search(this.holidayCriteria).then((result) => {
                this.holidays = result;
                this.total = result.total;
                this.isLoading = false;
            });
        },

        formatDate(dateString, salesChannel) {
            if (!dateString) return '-';

            return Shopware.Utils.format.date(dateString, {
                timeZone: shopTimeZone(salesChannel),
                month: '2-digit',
                day: '2-digit',
                hour: undefined,
                minute: undefined
            });
        }
    }
});
