import { useLiveQuery } from 'dexie-react-hooks';
import { countSavedTasks } from '@/lib/db/queries';

/**
 * The live count of the tasks on this device, demo tasks left out.
 * `undefined` only while the first local read is in progress.
 */
export function useSavedTaskCount(): number | undefined {
    return useLiveQuery(countSavedTasks, []);
}
