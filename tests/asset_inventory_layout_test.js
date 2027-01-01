window.addEventListener('load', function () {
    'use strict';
    var inventory = document.getElementById('inventoryTitle');
    var asset = document.getElementById('assetTitle');
    var inventoryMain = inventory.closest('main').getBoundingClientRect();
    var assetMain = asset.closest('main').getBoundingClientRect();
    var inventoryRect = inventory.getBoundingClientRect();
    var assetRect = asset.getBoundingClientRect();
    var inventoryButton = getComputedStyle(document.getElementById('inventoryButton'));
    var assetButton = getComputedStyle(document.getElementById('assetButton'));
    var inventoryActions = Array.from(document.querySelectorAll('.inventory-action'));
    var assetActions = Array.from(document.querySelectorAll('.asset-action'));
    var buttonsMatch = inventoryActions.every(function (button, index) {
        var other = assetActions[index];
        var a = button.getBoundingClientRect();
        var b = other.getBoundingClientRect();
        return Math.abs(a.width - b.width) < 1 && Math.abs(a.height - b.height) < 1 && Math.abs(a.left - b.left) < 1;
    });
    var inventoryHead = getComputedStyle(document.getElementById('inventoryTableHead'));
    var assetHead = getComputedStyle(document.getElementById('assetTableHead'));
    var headsMatch = inventoryHead.color === assetHead.color && inventoryHead.fontSize === assetHead.fontSize && inventoryHead.textTransform === assetHead.textTransform;
    var inventoryX = window.innerWidth <= 768 ? inventoryRect.left + inventoryRect.width / 2 : inventoryRect.left;
    var assetX = window.innerWidth <= 768 ? assetRect.left + assetRect.width / 2 : assetRect.left;
    var aligned = Math.abs(inventoryX - assetX) < 1
        && Math.abs((inventoryRect.top - inventoryMain.top) - (assetRect.top - assetMain.top)) < 1
        && getComputedStyle(inventory).fontSize === getComputedStyle(asset).fontSize
        && inventoryButton.fontSize === assetButton.fontSize
        && buttonsMatch && headsMatch
        && document.getElementById('assetSearch').getBoundingClientRect().width > 0;
    document.getElementById('result').textContent = aligned ? 'PASS' : 'FAIL: left ' + inventoryRect.left + '/' + assetRect.left + ', top ' + (inventoryRect.top - inventoryMain.top) + '/' + (assetRect.top - assetMain.top) + ', title ' + getComputedStyle(inventory).fontSize + '/' + getComputedStyle(asset).fontSize + ', button ' + inventoryButton.fontSize + '/' + assetButton.fontSize + ', parent ' + getComputedStyle(inventory.parentElement).marginLeft + '/' + getComputedStyle(inventory.parentElement).width + ', heading ' + getComputedStyle(inventory.parentElement.parentElement).justifyContent + '/' + getComputedStyle(inventory.parentElement.parentElement).alignItems + ', button-height ' + document.getElementById('inventoryButton').getBoundingClientRect().height + '/' + document.getElementById('assetButton').getBoundingClientRect().height;
});
