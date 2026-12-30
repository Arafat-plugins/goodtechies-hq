import type { ConversationSummary } from '@/Components/Messages/messages';
import { isViewingConversation } from '@/Components/Realtime/shell';

/** What a row of the chat list says, shared by a conversation's row and a folder's. */

/**
 * Messaging polish: the conversation open in front of the reader shows no unread pill — its
 * new messages are appearing in the thread beside this list, and they are marked read as soon
 * as they are drawn. A thread in a hidden or unfocused tab counts again.
 */
export function unreadShown(row: ConversationSummary): number {
    return isViewingConversation(row.id) ? 0 : row.unread_count;
}

export function unreadLabel(count: number): string {
    return count === 1 ? '1 unread message' : `${count} unread messages`;
}

export function conversationPreview(row: ConversationSummary): string {
    const last = row.last_message;

    if (!last) {
        if (row.type === 'group') {
            return row.member_count === 1 ? '1 member' : `${row.member_count ?? 0} members`;
        }

        return '';
    }

    if (row.type === 'dm') {
        return `${last.is_mine ? 'You: ' : ''}${last.excerpt}`;
    }

    return `${last.is_mine ? 'You' : (last.author ?? 'Somebody')}: ${last.excerpt}`;
}
