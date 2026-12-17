<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ArrowRightLeft, Check, TriangleAlert, Undo2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import ChangeRequestController from '@/actions/App/Http/Controllers/ChangeRequestController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { index as approvalsIndex } from '@/routes/approvals';

// ---- Tipos de los datos que manda ChangeRequestController@index ----
type FlagValue = {
    enabled: boolean;
    percentage: number;
    roles: string[];
    users?: string[]; // usuarios concretos
    users_off?: string[]; // usuarios concretos a los que se les apaga
};
type Item = {
    feature: string;
    feature_key: string;
    old_value: FlagValue; // cómo estaba al proponerlo
    new_value: FlagValue; // cómo quedará
    current_value: FlagValue; // cómo está ahora
    changed_since: boolean; // alguien lo cambió después de proponerlo
};
type Proposal = {
    id: number;
    application: string;
    role_labels: Record<string, string>;
    environment: string;
    source: string | null; // viene de "Pasar entre ambientes"
    requester: string;
    reason: string;
    status: 'pending' | 'approved' | 'rejected' | 'cancelled';
    decider: string | null;
    decided_at: string | null;
    decision_note: string | null;
    created_at: string;
    can_decide: boolean; // Release Manager o Admin (quien puede editar ese ambiente)
    can_cancel: boolean; // quien la propuso
    items: Item[];
};

defineProps<{
    pending: Proposal[];
    recent: Proposal[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Aprobaciones', href: approvalsIndex() }],
    },
});

const statusLabels: Record<Proposal['status'], string> = {
    pending: 'Pendiente',
    approved: 'Aprobada',
    rejected: 'Rechazada',
    cancelled: 'Retirada',
};

// Usuarios concretos: los nombra si son pocos ("usuarios 7, ana@…"), si no, cuántos.
function usersText(users: string[] | undefined): string {
    if (!users?.length) {
        return '';
    }

    return users.length <= 3
        ? ` · usuarios ${users.join(', ')}`
        : ` · +${users.length} usuarios`;
}

// Usuarios concretos apagados: igual, "apagado para 7, dani@…" o cuántos.
function usersOffText(users: string[] | undefined): string {
    if (!users?.length) {
        return '';
    }

    return users.length <= 3
        ? ` · apagado para ${users.join(', ')}`
        : ` · apagado para ${users.length} usuarios`;
}

function formatValue(
    value: FlagValue,
    roleLabels: Record<string, string>,
): string {
    if (!value.enabled) {
        return 'OFF' + usersText(value.users) + usersOffText(value.users_off);
    }

    const roles = value.roles
        .map((role) => roleLabels[role] ?? role)
        .join(', ');

    return (
        `ON · ${value.percentage}%` +
        (roles ? ` · solo ${roles}` : '') +
        usersText(value.users) +
        usersOffText(value.users_off)
    );
}

// ---------------- Aprobar / rechazar ----------------

const deciding = ref<{ proposal: Proposal; approve: boolean } | null>(null);
const decideForm = useForm({ note: '' });

function openDecide(proposal: Proposal, approve: boolean) {
    decideForm.reset();
    decideForm.clearErrors();
    deciding.value = { proposal, approve };
}

const decideOpen = computed({
    get: () => deciding.value !== null,
    set: (open: boolean) => {
        if (!open) {
            deciding.value = null;
        }
    },
});

function decide() {
    if (!deciding.value) {
        return;
    }

    const { proposal, approve } = deciding.value;
    const url = approve
        ? ChangeRequestController.approve.url(proposal.id)
        : ChangeRequestController.reject.url(proposal.id);

    decideForm.post(url, {
        preserveScroll: true,
        onSuccess: () => (deciding.value = null),
    });
}

function withdraw(proposal: Proposal) {
    if (confirm(`¿Retirar la propuesta #${proposal.id}?`)) {
        router.delete(ChangeRequestController.cancel.url(proposal.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head title="Aprobaciones" />

    <div class="flex flex-col gap-6 p-4">
        <Heading
            title="Aprobaciones"
            description="Cambios en producción propuestos por un Developer. Los aprueba (se aplican al momento) o rechaza un Release Manager o Admin."
        />

        <section class="grid gap-4">
            <h2 class="text-sm font-medium text-muted-foreground">
                Pendientes ({{ pending.length }})
            </h2>

            <p
                v-if="pending.length === 0"
                class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
            >
                No hay propuestas pendientes.
            </p>

            <article
                v-for="proposal in pending"
                :key="proposal.id"
                class="grid gap-3 rounded-xl border p-4"
            >
                <header
                    class="flex flex-wrap items-start justify-between gap-2"
                >
                    <div>
                        <div class="font-medium">
                            #{{ proposal.id }} · {{ proposal.application }} ·
                            {{ proposal.environment }}
                        </div>
                        <p class="text-sm text-muted-foreground">
                            {{ proposal.requester }} · {{ proposal.created_at }}
                            <span
                                v-if="proposal.source"
                                class="ml-1 inline-flex items-center gap-1"
                            >
                                · <ArrowRightLeft class="size-3" /> copiado de
                                {{ proposal.source }}
                            </span>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <template v-if="proposal.can_decide">
                            <Button
                                size="sm"
                                @click="openDecide(proposal, true)"
                            >
                                <Check /> Aprobar
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                @click="openDecide(proposal, false)"
                            >
                                <X /> Rechazar
                            </Button>
                        </template>
                        <Button
                            v-if="proposal.can_cancel"
                            size="sm"
                            variant="ghost"
                            @click="withdraw(proposal)"
                        >
                            <Undo2 /> Retirar
                        </Button>
                    </div>
                </header>

                <p class="text-sm">
                    <span class="text-muted-foreground">Motivo:</span>
                    {{ proposal.reason }}
                </p>

                <div class="overflow-x-auto rounded-md border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50 text-left">
                            <tr>
                                <th class="p-2 font-medium">Flag</th>
                                <th class="p-2 font-medium">Ahora</th>
                                <th class="p-2 font-medium">Quedará</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="item in proposal.items"
                                :key="item.feature_key"
                                class="border-t align-top"
                            >
                                <td class="p-2">
                                    {{ item.feature }}
                                    <code
                                        class="block text-xs text-muted-foreground"
                                        >{{ item.feature_key }}</code
                                    >
                                </td>
                                <td class="p-2 whitespace-nowrap">
                                    {{
                                        formatValue(
                                            item.current_value,
                                            proposal.role_labels,
                                        )
                                    }}
                                    <span
                                        v-if="item.changed_since"
                                        class="mt-1 flex items-center gap-1 text-xs whitespace-normal text-amber-700 dark:text-amber-400"
                                    >
                                        <TriangleAlert
                                            class="size-3 shrink-0"
                                        />
                                        Cambió después de proponerlo (era
                                        {{
                                            formatValue(
                                                item.old_value,
                                                proposal.role_labels,
                                            )
                                        }})
                                    </span>
                                </td>
                                <td class="p-2 font-medium whitespace-nowrap">
                                    {{
                                        formatValue(
                                            item.new_value,
                                            proposal.role_labels,
                                        )
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </article>
        </section>

        <section v-if="recent.length" class="grid gap-2">
            <h2 class="text-sm font-medium text-muted-foreground">Recientes</h2>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="p-3 font-medium">Propuesta</th>
                            <th class="p-3 font-medium">Flags</th>
                            <th class="p-3 font-medium">Resultado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="proposal in recent"
                            :key="proposal.id"
                            class="border-t align-top"
                        >
                            <td class="p-3">
                                <div class="font-medium">
                                    #{{ proposal.id }} ·
                                    {{ proposal.application }} ·
                                    {{ proposal.environment }}
                                </div>
                                <div class="text-xs text-muted-foreground">
                                    {{ proposal.requester }}:
                                    {{ proposal.reason }}
                                </div>
                            </td>
                            <td class="p-3 text-xs">
                                <div
                                    v-for="item in proposal.items"
                                    :key="item.feature_key"
                                >
                                    {{ item.feature }}:
                                    {{
                                        formatValue(
                                            item.old_value,
                                            proposal.role_labels,
                                        )
                                    }}
                                    →
                                    {{
                                        formatValue(
                                            item.new_value,
                                            proposal.role_labels,
                                        )
                                    }}
                                </div>
                            </td>
                            <td class="p-3">
                                <Badge
                                    :variant="
                                        proposal.status === 'approved'
                                            ? 'default'
                                            : 'secondary'
                                    "
                                >
                                    {{ statusLabels[proposal.status] }}
                                </Badge>
                                <div class="mt-1 text-xs text-muted-foreground">
                                    {{ proposal.decider }} ·
                                    {{ proposal.decided_at }}
                                </div>
                                <div
                                    v-if="proposal.decision_note"
                                    class="text-xs"
                                >
                                    {{ proposal.decision_note }}
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <Dialog v-model:open="decideOpen">
        <DialogContent v-if="deciding">
            <DialogHeader>
                <DialogTitle>
                    {{ deciding.approve ? 'Aprobar' : 'Rechazar' }} la propuesta
                    #{{ deciding.proposal.id }}
                </DialogTitle>
                <DialogDescription>
                    <template v-if="deciding.approve">
                        Se aplica ya en {{ deciding.proposal.environment }}, a
                        tu nombre: {{ deciding.proposal.items.length }} flag(s).
                        En el historial queda quién lo propuso.
                    </template>
                    <template v-else>
                        No se cambia nada.
                        {{ deciding.proposal.requester }} verá el motivo.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="decide">
                <p
                    v-if="
                        deciding.approve &&
                        deciding.proposal.items.some((i) => i.changed_since)
                    "
                    class="rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                >
                    Algún flag cambió después de proponerse: se aplicará lo
                    propuesto igualmente.
                </p>

                <div class="grid gap-2">
                    <Label for="decide-note">
                        {{
                            deciding.approve
                                ? 'Nota (opcional)'
                                : 'Por qué se rechaza'
                        }}
                    </Label>
                    <textarea
                        id="decide-note"
                        v-model="decideForm.note"
                        rows="2"
                        :required="!deciding.approve"
                        class="rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    />
                    <InputError :message="decideForm.errors.note" />
                    <InputError
                        :message="
                            (decideForm.errors as Record<string, string>)
                                .approve
                        "
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="deciding = null"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        :variant="deciding.approve ? 'default' : 'destructive'"
                        :disabled="decideForm.processing"
                    >
                        {{
                            deciding.approve ? 'Aprobar y aplicar' : 'Rechazar'
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
