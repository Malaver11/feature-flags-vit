/**
 * Pequeño helper para llamar endpoints de Laravel que responden JSON
 * (reservar/liberar flags en la Fase 4 y el buscador de usuarios concretos).
 *
 * Laravel protege las rutas web contra CSRF. Al cargar la página, Laravel deja
 * una cookie "XSRF-TOKEN"; basta con devolverla en la cabecera "X-XSRF-TOKEN".
 */
export type JsonResult<T> = { ok: boolean; status: number; data: T };

export function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export async function jsonRequest<T = unknown>(
    method: 'GET' | 'POST' | 'DELETE',
    url: string,
): Promise<JsonResult<T>> {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json', // pedimos JSON (también para errores)
            'X-XSRF-TOKEN': xsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin', // envía la cookie de sesión
    });

    // 204 No Content no trae cuerpo
    const data = response.status === 204 ? null : await response.json();

    return { ok: response.ok, status: response.status, data: data as T };
}
