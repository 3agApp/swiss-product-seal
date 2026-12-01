import { useSyncExternalStore } from 'react';

const mql =
    typeof window === 'undefined'
        ? undefined
        : window.matchMedia('(pointer: coarse)');

function mediaQueryListener(callback: (event: MediaQueryListEvent) => void) {
    if (!mql) {
        return () => {};
    }

    mql.addEventListener('change', callback);

    return () => {
        mql.removeEventListener('change', callback);
    };
}

function isPointedAtByFinger(): boolean {
    return mql?.matches ?? false;
}

function getServerSnapshot(): boolean {
    return false;
}

/**
 * Whether the reader is pointing with a finger rather than a mouse: a
 * phone or a tablet, whatever the width of its screen.
 */
export function useIsTouchScreen(): boolean {
    return useSyncExternalStore(
        mediaQueryListener,
        isPointedAtByFinger,
        getServerSnapshot,
    );
}
