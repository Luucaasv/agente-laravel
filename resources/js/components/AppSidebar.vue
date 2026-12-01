<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { MessageSquare, UserRoundCog, Users } from '@lucide/vue';
import ChatController from '@/actions/App/Http/Controllers/ChatController';
import PresetController from '@/actions/App/Http/Controllers/PresetController';
import UserPresetController from '@/actions/App/Http/Controllers/UserPresetController';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Chat',
        href: ChatController.index(),
        icon: MessageSquare,
    },
    {
        title: 'Roles',
        href: PresetController.index(),
        icon: UserRoundCog,
    },
    {
        title: 'Users',
        href: UserPresetController.index(),
        icon: Users,
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="ChatController.index()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
