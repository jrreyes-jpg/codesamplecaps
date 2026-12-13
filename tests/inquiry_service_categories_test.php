<?php
require_once dirname(__DIR__) . '/config/inquiry_service_categories.php';

$common = inquiry_common_service_categories();
if (count($common) !== 4 || count(array_unique($common)) !== 4
    || inquiry_service_categories('Other / Not sure yet') !== [...$common, 'Other / Not sure yet']
    || inquiry_service_categories('Other Service') !== [...$common, 'Other Service']) {
    throw new RuntimeException('Inquiry category options are inconsistent.');
}
if (!inquiry_other_service_details_valid(str_repeat('a', 250))
    || inquiry_other_service_details_valid(str_repeat('a', 251))
    || inquiry_other_service_details_valid('123')) {
    throw new RuntimeException('Other service validation is incorrect.');
}
$fullText = 'Project description' . "\n\nOther service details: " . str_repeat('a', 250);
[$projectDescription, $otherDetails] = inquiry_service_description_parts($fullText);
if ($projectDescription !== 'Project description' || $otherDetails !== str_repeat('a', 250)
    || !str_ends_with(inquiry_other_service_preview($otherDetails), '...')
    || inquiry_other_service_preview('') !== 'Other Service') {
    throw new RuntimeException('Other service details or preview is incorrect.');
}
echo "inquiry_service_categories_test: OK\n";
