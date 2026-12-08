<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    AppWindow,
    ClipboardCheck,
    DatabaseBackup,
    History,
    TriangleAlert,
    Kanban,
    LayoutGrid,
    ToggleRight,
    Users,
} from '@lucide/vue';
import { computed } from 'vue';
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
import { dashboard } from '@/routes';
import { index as auditIndex } from '@/routes/audit';
import { index as applicationsIndex } from '@/routes/applications';
import { index as approvalsIndex } from '@/routes/approvals';
import { index as backupsIndex } from '@/routes/backups';
import { index as boardIndex } from '@/routes/board';
import { index as errorsIndex } from '@/routes/errors';
import { index as flagsIndex } from '@/routes/flags';
import { index as usersIndex } from '@/routes/users';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Feature Flags',
        href: flagsIndex(),
        icon: ToggleRight,
    },
    {
        title: 'Aplicaciones',
        href: applicationsIndex(),
        icon: AppWindow,
    },
    {
        title: 'Historial',
        href: auditIndex(),
        icon: History,
    },
    {
        title: 'Tablero',
        href: boardIndex(),
        icon: Kanban,
    },
];

const page = usePage();
const navItems = computed<NavItem[]>(() => [
    ...mainNavItems,
    // Con el número de propuestas que este usuario puede aprobar.
    {
        title: 'Aprobaciones',
        href: approvalsIndex(),
        icon: ClipboardCheck,
        badge: (page.props.pendingApprovals as number | undefined) ?? 0,
    },
    // Todos pueden reportar un problema; el número (abiertos) solo lo ven Admin y Developer.
    {
        title: 'Reporte',
        href: errorsIndex(),
        icon: TriangleAlert,
        badge: (page.props.openErrors as number | undefined) ?? 0,
    },
    // "Usuarios" y "Copias de seguridad" solo le sirven al Admin (el servidor lo vuelve a comprobar).
    ...(page.props.auth.user?.role === 'admin'
        ? [
              { title: 'Usuarios', href: usersIndex(), icon: Users },
              {
                  title: 'Copias de seguridad',
                  href: backupsIndex(),
                  icon: DatabaseBackup,
              },
          ]
        : []),
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="navItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
