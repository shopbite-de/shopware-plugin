import './page/shopbite-delivery_area-list';
import './page/shopbite-delivery_area-detail';
import enGB from './snippet/en-GB.json';
import deDE from './snippet/de-DE.json';

Shopware.Module.register('shopbite-delivery_area', {
    type: 'plugin',
    name: 'Delivery areas',
    title: 'shopbite-delivery_area.general.mainMenuItemGeneral',
    description: 'shopbite-delivery_area.general.descriptionText',
    color: '#ff3d58',
    icon: 'regular-truck',

    snippets: {
        'en-GB': enGB,
        'de-DE': deDE
    },

    routes: {
        list: {
            component: 'shopbite-delivery_area-list',
            path: 'list'
        },
        detail: {
            component: 'shopbite-delivery_area-detail',
            path: 'detail/:id',
            meta: {
                parentPath: 'shopbite.delivery_area.list'
            }
        },
        create: {
            component: 'shopbite-delivery_area-detail',
            path: 'create',
            meta: {
                parentPath: 'shopbite.delivery_area.list'
            }
        }
    },

    navigation: [{
        label: 'shopbite-delivery_area.general.mainMenuItemGeneral',
        color: '#ff3d58',
        path: 'shopbite.delivery_area.list',
        icon: 'regular-truck',
        parent: 'shopbite.main.index',
        position: 105
    }]
});
