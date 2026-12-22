import template from './shopbite-delivery_area-detail.html.twig';

const { Component, Mixin } = Shopware;

Component.register('shopbite-delivery_area-detail', {
    template,

    inject: [
        'repositoryFactory'
    ],

    mixins: [
        Mixin.getByName('notification')
    ],

    data() {
        return {
            deliveryArea: null,
            postalCodes: [],
            isLoading: false,
            processSuccess: false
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
        }
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            if (this.$route.params.id) {
                this.isLoading = true;
                this.deliveryAreaRepository.get(this.$route.params.id).then((result) => {
                    this.deliveryArea = result;
                    this.postalCodes = result.postalCodes.map((entry) => ({ ...entry }));
                    this.isLoading = false;
                });

                return;
            }

            this.deliveryArea = Object.assign(this.deliveryAreaRepository.create(), {
                name: '',
                active: true,
                position: 0,
                minimumOrderValue: 0,
                deliveryFee: 0
            });
            this.addPostalCode();
        },

        addPostalCode() {
            this.postalCodes.push({ postalCode: '', locality: null });
        },

        onSave() {
            const area = this.deliveryArea;
            // Rows without a postal code are dropped.
            area.postalCodes = this.postalCodes
                .map(({ postalCode, locality }) => ({
                    postalCode: (postalCode ?? '').trim(),
                    locality: (locality ?? '').trim() || null
                }))
                .filter(({ postalCode }) => postalCode !== '');

            if (!area.name?.trim() || !area.salesChannelId || area.postalCodes.length === 0) {
                this.createNotificationError({
                    title: this.$tc('shopbite-delivery_area.detail.errorTitle'),
                    message: this.$tc('shopbite-delivery_area.detail.errorIncomplete')
                });

                return;
            }

            this.isLoading = true;

            this.deliveryAreaRepository.save(area).then(() => {
                this.processSuccess = true;
                this.$router.push({ name: 'shopbite.delivery_area.list' });
            }).catch((exception) => {
                this.createNotificationError({
                    title: this.$tc('shopbite-delivery_area.detail.errorTitle'),
                    message: exception.message
                });
            }).finally(() => {
                this.isLoading = false;
            });
        }
    }
});
