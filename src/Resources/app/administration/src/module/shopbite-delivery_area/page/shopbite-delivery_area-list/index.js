import template from './shopbite-delivery_area-list.html.twig';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

Component.register('shopbite-delivery_area-list', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('listing')
    ],

    data() {
        return {
            deliveryAreas: null,
            isLoading: true
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle()
        };
    },

    computed: {
        deliveryAreaRepository() {
            return this.repositoryFactory.create('shopbite_delivery_area');
        },

        columns() {
            const column = (property, label, options = {}) => ({
                property,
                label: `shopbite-delivery_area.list.${label}`,
                allowResize: true,
                ...options
            });

            return [
                column('name', 'columnName', { routerLink: 'shopbite.delivery_area.detail', primary: true }),
                column('salesChannel.name', 'columnSalesChannel'),
                column('postalCodes', 'columnPostalCodes', { sortable: false }),
                column('minimumOrderValue', 'columnMinimumOrderValue', { align: 'right' }),
                column('deliveryFee', 'columnDeliveryFee', { align: 'right' }),
                column('position', 'columnPosition', { align: 'right' }),
                column('active', 'columnActive', { inlineEdit: 'boolean' })
            ];
        },

        deliveryAreaCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            criteria.setTerm(this.term);
            // The order in which the plugin picks an area, see DeliveryAreas::active().
            ['salesChannel.name', 'position', 'name', 'id'].forEach((field) => {
                criteria.addSorting(Criteria.sort(field, 'ASC'));
            });
            criteria.addAssociation('salesChannel');

            return criteria;
        }
    },

    methods: {
        getList() {
            this.isLoading = true;

            return this.deliveryAreaRepository.search(this.deliveryAreaCriteria).then((result) => {
                this.deliveryAreas = result;
                this.total = result.total;
                this.isLoading = false;
            });
        },

        formatPostalCodes(postalCodes) {
            return postalCodes
                .map(({ postalCode, locality }) => (locality ? `${postalCode} ${locality}` : postalCode))
                .join(', ');
        },

        formatPrice(value) {
            return Shopware.Utils.format.currency(value, Shopware.Context.app.systemCurrencyISOCode);
        }
    }
});
