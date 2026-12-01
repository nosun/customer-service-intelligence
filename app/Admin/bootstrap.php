<?php

use Encore\Admin\Facades\Admin;
use Encore\Admin\Form;
use Encore\Admin\Grid;

// Keep these lightweight assets available when docs are opened through PJAX.
Admin::css('/css/admin-documentation.css');
Admin::js('/js/admin-documentation.js');

Grid::init(function (Grid $grid): void {
    $grid->disableExport();
    $grid->disableColumnSelector();
    $grid->disableBatchActions();
});

Form::forget(['map', 'editor']);
