/**
 * The meaning -> color map of the badges, the twin of Service/BadgeColor.php (keep in step; the data values never change, only the class does):
 * mpBadgeColor('production') -> 'green', mpBadgeClass('failed') -> 'badge-red'.
 */
(function (root) {
    'use strict';

    var MAP = {
        green: ['production', 'success', 'active', 'published', 'completed', 'sent'],
        red: ['failed', 'danger', 'unpublished', 'error', 'bounced', 'remove'],
        orange: ['pending', 'paused', 'warning', 'distinct', 'condition', 'working', 'queued', 'rebuilding'],
        blue: ['info', 'flag', 'restart', 'version', 'translation', 'duplicate'],
        purple: ['test', 'action', 'abtest', 'clone'],
        teal: ['emailtype', 'settings'],
        gray: ['neutral', 'inactive', 'locked', 'move', 'empty'],
        'cool-gray': ['draft']
    };
    var BY = {};
    Object.keys(MAP).forEach(function (color) { MAP[color].forEach(function (meaning) { BY[meaning] = color; }); });

    root.mpBadgeColor = function (meaning) { return BY[String(meaning)] || 'gray'; };
    root.mpBadgeClass = function (meaning) { return 'badge-' + root.mpBadgeColor(meaning); };
}(window));
