import { createInertiaApp } from '@inertiajs/vue3';
import type { DefineComponent } from 'vue';
import '../css/app.css';
const pages = import.meta.glob<DefineComponent>('./pages/*.vue', { eager: true, import: 'default' });
void createInertiaApp({ resolve: (name) => pages['./pages/' + name + '.vue'], progress: false });
