(function () {
    'use strict';

    // Unang check ay baseline; bagong items lang ang iaanunsyo.
    window.EdgeNotificationTracker = {
        create: function () {
            let lastId = null;
            return function (latestId, items, idKey) {
                const currentId = Math.max(0, Number.parseInt(latestId, 10) || 0);
                const previousId = lastId;
                lastId = currentId;
                if (previousId === null || currentId <= previousId) return [];
                return (Array.isArray(items) ? items : []).filter(function (item) {
                    const id = Number.parseInt(item[idKey], 10) || 0;
                    return id > previousId && id <= currentId;
                });
            };
        },
    };
})();
