<?php

require_once _ROOT . '/vendor/autoload.php';

/**
 * Импорт прайсов
 *
 * @author    Seka
 */

class Catalog_Prices_Import extends Catalog_Prices
{

    const SESS_KEY = 'price-import';

    /**
     * Проверка файла, загруженного через форму
     * @param array $fileArr Что-то вроде $_FILES['file']
     * @return    bool|string
     */
    function checkFile(array $fileArr): bool|string
    {
        $fileName = trim($fileArr['name']);

        if ($fileName === '') {
            return 'Загрузите файл с прайсом!';
        }

        $e = explode('.', $fileName);
        $ext = mb_strtolower(trim(array_pop($e)));
        if ($ext !== 'xls' && $ext !== 'xlsx') {
            return 'Загрузите файл в формате Excel!';
        }

        if (empty($fileArr['tmp_name']) || !is_file($fileArr['tmp_name'])) {
            return 'Загрузите файл с прайсом!';
        }

        try {
            \PhpOffice\PhpSpreadsheet\IOFactory::identify($fileArr['tmp_name']);
        } catch (\Throwable $e) {
            return 'Загруженный файл не удаётся прочитать как Excel файл! Вероятно, файл был повреждён, либо ваша версия Excel не подходит для импорта прайсов.';
        }

        return true;
    }


    /**
     * Обработка файла и получение из него различий по сериям и товарам, кот. необходимо внести в БД
     * Полученные данные запоминаются в сессию
     * @param string $file Путь к файлу ($_FILES['file']['tmp_name'])
     */
    function loadData($file)
    {
        Catalog_Prices_Export::prepareRuntime();

        // Парсим файл
        list($series, $items) = $this->parse($file);
        MySQL::pingOrReconnect();

        // Определяем различия в данных из файала и в БД
        list($updSeries, $updItemsDiscount) = $this->diffSeries($series);
        $updItems = $this->diffItems($items);

        // Скидка, установленная для серии приоритетнее скидки товара
        foreach ($updItemsDiscount as $itemId => $d) {
            if (!isset($updItems[$itemId])) {
                $updItems[$itemId] = array();
            }
            $updItems[$itemId]['discount'] = $d;
        }

        /*print_array($updSeries);
        print_array($updItemsDiscount);
        print_array($updItems);
        exit;*/

        // Сохраняем различия файла и БД в сессию
        $_SESSION[self::SESS_KEY] = array($updSeries, $updItems);
    }


    /** Есть ли в сессии данные из файла для сохранения в БД
     * @return bool
     */
    function isDataLoaded()
    {
        return is_array($_SESSION[self::SESS_KEY]);
    }


    /**
     * Удаление данных для сохранения в БД из сесии
     */
    function clearDataLoaded()
    {
        unset($_SESSION[self::SESS_KEY]);
    }


    /** Возвращаем все данные для обновления (для предпросмотра изменений)
     * @return array
     */
    function getDataLoaded()
    {
        return $_SESSION[self::SESS_KEY];
    }


    /**
     * Сохраняем изменения в БД
     * @return bool
     */
    function saveData2DB()
    {
        if (!self::isDataLoaded()) {
            return false;
        }

        Catalog_Prices_Export::prepareRuntime();
        MySQL::pingOrReconnect();

        list($updSeries, $updItems) = $_SESSION[self::SESS_KEY];
        //print_array($updSeries); print_array($updItems); exit;
        self::clearDataLoaded();

        $oSeries = new Catalog_Series();
        $oSeriesOptions = new Catalog_Series_Options();
        $oItems = new Catalog_Items();
        $oItemsGroups = new Catalog_Items_Groups();
        $oItems2Materials = new Catalog_Items_2Materials();

        // Получаем названия групп товаров (по сериям)
        $item2series = array();
        $groupsNames = array();
        if (count($updItems)) {
            $item2series = $oItems->getHash(
                'id, series_id',
                '`id` IN (' . implode(',', array_keys($updItems)) . ')'
            );
            if (count($item2series)) {
                $series2cat = $oSeries->getHash(
                    'id, category_id',
                    '`id` IN (' . implode(',', array_unique($item2series)) . ')'
                );
                $groupsByCats = array();
                foreach (array_unique($series2cat) as $cId) {
                    $groupsByCats[$cId] = $oItemsGroups->getHash(
                        'id, name',
                        '`category_id` = ' . $cId,
                        'order'
                    );
                }
                foreach ($series2cat as $sId => $cId) {
                    $groupsNames[$sId] = $groupsByCats[$cId];
                }
            }
        }
        //print_array($groupsNames); exit;

        // Серии
        foreach ($updSeries as $sId => $upd) {
            if (isset($upd['options'])) {
                $oSeriesOptions->delCond('`series_id` = ' . $sId);
                foreach ($upd['options'] as $o) {
                    $n = trim($o['name']);
                    $v = trim($o['value']);
                    if ($n !== '' && $v !== '') {
                        $oSeriesOptions->add(array(
                            'series_id' => $sId,
                            'name' => $n,
                            'value' => $v
                        ));
                    }
                }
                unset($upd['options']);

                // Автозаметка
                $oSeries->makeNotes(Catalog_Series::NOTE_SERIES_CHANGE, $sId);
            }

            if (count($upd)) {
                // update
                $oSeries->upd($sId, $upd);

                // Автозаметка
                $oSeries->makeNotes(Catalog_Series::NOTE_SERIES_CHANGE, $sId);
            }
        }

        // Товары
        foreach ($updItems as $iId => $upd) {
            $sId = isset($item2series[$iId]) ? $item2series[$iId] : 0;

            if (isset($upd['group'])) {
                // Определяем ID группы товаров
                $gName = trim($upd['group']);
                $gId = 0;
                if (isset($groupsNames[$sId]) && in_array($gName, $groupsNames[$sId])) {
                    $gId = array_search($gName, $groupsNames[$sId]);
                }/*else{
					// Нужно создать группу товаров
					$gId = $oItemsGroups->add(array(
						'name'		=> $gName,
						'series_id'	=> $sId
					));
				}*/
                $upd['group_id'] = $gId;
                unset($upd['group']);

                // Автозаметка
                $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_CHANGE, $sId);
            }

            if (isset($upd['materials'])) {
                // Сохраняем материалы и цены по ним
                $oItems2Materials->delCond('`item_id` = ' . $iId);
                foreach ($upd['materials'] as $mId => $m) {
                    $oItems2Materials->add(array(
                        'material_id' => $mId,
                        'item_id' => $iId,
                        'currency' => $m['currency'],
                        'price' => $m['price']
                    ));
                }
                unset($upd['materials']);

                // Автозаметка
                $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_PRICE, $sId);
            }

            if (isset($upd['name']) || isset($upd['art'])) {
                // Генерим новый URL для товара
                $upd['url'] = Catalog_Items::generateUrl(
                    $iId,
                    isset($upd['name']) ? $upd['name'] : '',
                    isset($upd['art']) ? $upd['art'] : ''
                );
            }

            if (count($upd)) {
                // update
                $oItems->upd($iId, $upd);

                // Автозаметки
                if (isset($upd['price']) || isset($upd['currency'])) {
                    $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_PRICE, $sId);
                }
                if (isset($upd['extra_charge'])) {
                    $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_EXTRA, $sId);
                }
                if (isset($upd['discount'])) {
                    $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_DISCOUNT, $sId);
                }
                unset($upd['price'], $upd['currency'], $upd['extra_charge'], $upd['discount']);
                if (count($upd)) {
                    $oSeries->makeNotes(Catalog_Series::NOTE_ITEM_CHANGE, $sId);
                }
            }
        }

        return true;
    }


    /**
     * Парсим XLS-файл и получаем данные о сериях и товарах в нём
     *
     * @param string $file
     * @return    array    array($series, $items)    Массивы с данными из файла
     */
    protected function parse(string $file): array
    {
        $oPHPExcel = $this->loadSpreadsheet($file);

        $sheetNames = $oPHPExcel->getSheetNames();
        if (isset($sheetNames[0])) {
            $oPHPExcel->setActiveSheetIndexByName($sheetNames[0]);
        }

        $aSheet = $oPHPExcel->getActiveSheet();
        $highestRow = min((int)$aSheet->getHighestDataRow(), 50000);
        $highestColumn = $aSheet->getHighestDataColumn();
        $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);

        // Шапка первого блока на первых строках — не сканируем весь лист
        $itemsFirstCol = false;
        $headerScanRows = min(5, $highestRow);
        for ($row = 1; $row <= $headerScanRows; ++$row) {
            $lastIdCol = false;
            for ($col = 1; $col <= $highestColumnIndex; ++$col) {
                if ($this->cellText($aSheet, $col, $row) === 'ID') {
                    $lastIdCol = $col;
                }
            }
            if ($lastIdCol !== false) {
                $itemsFirstCol = $lastIdCol;
                break;
            }
        }

        // Определяем назначение колонок
        $colsSeries = [];
        $colsItems = [];

        for ($col = 1; $col <= $highestColumnIndex; ++$col) {
            $value = $this->cellText($aSheet, $col, 1);

            if ($itemsFirstCol === false || $col < $itemsFirstCol) {
                $fld = array_search($value, self::$fldsSeries);
                if ($fld !== false) {
                    $colsSeries[$fld] = $col;
                }
            } else {
                $fld = array_search($value, self::$fldsItems);
                if ($fld !== false) {
                    $colsItems[$fld] = $col;
                }
            }
        }

        MySQL::pingOrReconnect();

        $oSuppliers = new Catalog_Suppliers();
        $suppNames = $oSuppliers->getHash('id, name', '', 'name');

        $series = [];
        $items = [];
        $matCols = [];
        $seriesIdCol = $colsSeries[self::FLD_SERIES_ID] ?? null;
        $itemIdCol = $colsItems[self::FLD_ITEMS_ID] ?? null;

        for ($row = 1; $row <= $highestRow; ++$row) {
            // Ищем серию в строке
            $sId = $seriesIdCol ? intval($this->cellText($aSheet, $seriesIdCol, $row)) : 0;
            if ($sId) {
                $sInfo = [];

                foreach ($colsSeries as $fld => $col) {
                    if ($fld === self::FLD_SERIES_CATEGORY) {
                        continue;
                    } elseif ($fld === self::FLD_SERIES_SUPPLIER) {
                        $val = $this->cellText($aSheet, $col, $row);
                        $suppId = array_search($val, $suppNames);
                        if ($suppId) {
                            $sInfo['supplier_id'] = $suppId;
                        }
                    } elseif ($fld === self::FLD_SERIES_EXTRA) {
                        $val = $this->cellNumber($aSheet, $col, $row);
                        $sInfo['extra_charge'] = Catalog::percent2num($val, Catalog::PC_INCREASE);
                    } elseif ($fld === self::FLD_SERIES_DISCOUNT) {
                        $val = $this->cellNumber($aSheet, $col, $row);
                        if ($val > 0 && $val < 99) {
                            $sInfo['discount'] = Catalog::percent2num($val, Catalog::PC_DECREASE);
                        }
                    } else {
                        $sInfo[$fld] = $this->cellText($aSheet, $col, $row);
                    }
                }

                if ($this->cellText($aSheet, 'B', $row + 1) === 'Параметр'
                    && $this->cellText($aSheet, 'C', $row + 1) === 'Значение') {
                    $options = [];
                    $rowOffset = 2;
                    while (1) {
                        $name = $this->cellText($aSheet, 'B', $row + $rowOffset);
                        $val = $this->cellText($aSheet, 'C', $row + $rowOffset);

                        if ($name === '' && $val === '') {
                            break;
                        }

                        $options[] = array(
                            'name' => $name,
                            'value' => $val
                        );
                        $rowOffset++;
                    }
                    $sInfo['options'] = $options;
                }

                $series[$sId] = $sInfo;
            }

            if ($itemIdCol === null) {
                continue;
            }

            $iId = intval($this->cellText($aSheet, $itemIdCol, $row));

            if ($iId) {
                $iInfo = array();
                foreach ($colsItems as $fld => $col) {
                    if ($fld === self::FLD_ITEMS_PRICES) {
                        $val = $this->cellNumber($aSheet, $col, $row, true);
                        $iInfo['extra_charge'] = Catalog::percent2num($val, Catalog::PC_INCREASE);
                    } elseif ($fld === self::FLD_ITEMS_DISCOUNT) {
                        $val = $this->cellNumber($aSheet, $col, $row, true);
                        if ($val > 99) {
                            $val = 0;
                        }
                        $iInfo['discount'] = Catalog::percent2num($val, Catalog::PC_DECREASE);
                    } else {
                        $iInfo[$fld] = $this->cellText($aSheet, $col, $row);
                    }
                }

                if (isset($colsItems[self::FLD_ITEMS_PRICES])) {
                    $colIn = max($colsItems) + 1;
                    $colOut = $colIn + 1;
                    $iInfo['price_in'] = $this->cellNumber($aSheet, $colIn, $row, true);
                    $iInfo['price_out'] = $this->cellNumber($aSheet, $colOut, $row, true);

                    $formatCode = (string)$aSheet->getStyle([$colIn, $row])->getNumberFormat()->getFormatCode();
                    $iInfo['currency'] = strpos($formatCode, '$') !== false ? Catalog::USD : Catalog::RUB;

                    if (count($matCols)) {
                        $materials = array();
                        foreach ($matCols as $matId => $col) {
                            $raw = $this->cellRaw($aSheet, $col, $row, true);
                            if ($raw === '' || $raw === null) {
                                continue;
                            }
                            $price = $this->toNumber($raw);
                            $matFormat = (string)$aSheet->getStyle([$col, $row])->getNumberFormat()->getFormatCode();
                            $materials[$matId] = [
                                'price' => $price,
                                'currency' => strpos($matFormat, '$') !== false ? Catalog::USD : Catalog::RUB
                            ];
                        }

                        $iInfo['materials'] = $materials;
                    }
                }

                $items[$iId] = $iInfo;
            } elseif ($this->cellText($aSheet, $itemIdCol, $row) === self::$fldsItems[self::FLD_ITEMS_ID]) {
                $col = max($colsItems) + 3;
                $matCols = [];

                while (1) {
                    $matId = $this->cellText($aSheet, $col, $row);
                    if ($matId === '') {
                        break;
                    }

                    $e = explode('(', rtrim($matId, ')'));
                    $matId = intval(array_pop($e));
                    if ($matId) {
                        $matCols[$matId] = $col;
                    }
                    $col += 2;
                }
            }
        }

        $oPHPExcel->disconnectWorksheets();
        unset($oPHPExcel, $aSheet);

        return array($series, $items);
    }

    protected function loadSpreadsheet(string $file)
    {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file);
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }
        return $reader->load($file);
    }

    protected function cellRaw($sheet, $col, $row, bool $calculated = false)
    {
        $cell = is_int($col)
            ? $sheet->getCell([$col, $row])
            : $sheet->getCell($col . $row);

        if ($calculated) {
            $old = $cell->getOldCalculatedValue();
            $val = $cell->getValue();
            if (is_string($val) && $val !== '' && $val[0] === '=') {
                if ($old !== null && $old !== '') {
                    return $old;
                }
                try {
                    return $cell->getCalculatedValue();
                } catch (\Throwable $e) {
                    return $old;
                }
            }
            return $val;
        }

        return $cell->getValue();
    }

    protected function cellText($sheet, $col, $row, bool $calculated = false): string
    {
        return $this->toText($this->cellRaw($sheet, $col, $row, $calculated));
    }

    protected function cellNumber($sheet, $col, $row, bool $calculated = false): float
    {
        return $this->toNumber($this->cellRaw($sheet, $col, $row, $calculated));
    }

    protected function toText($value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if (is_object($value)) {
            if (method_exists($value, 'getPlainText')) {
                return trim($value->getPlainText());
            }
            return trim((string)$value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        return trim((string)$value);
    }

    protected function toNumber($value): float
    {
        if (is_int($value) || is_float($value)) {
            return abs((float)$value);
        }
        $text = $this->toText($value);
        if ($text === '') {
            return 0.0;
        }
        $text = str_replace(["\xc2\xa0", ' '], '', $text);
        $text = str_replace(',', '.', $text);
        $text = preg_replace('/[^0-9.\-]/', '', (string)$text);
        return is_numeric($text) ? abs((float)$text) : 0.0;
    }


    /** Находим разницу в данных по сериям из файла и в БД, определяем, что нужно изменить в базе
     * @param array $series Массив в данными по сериям из файла (из метода parse())
     * @return    array    array($updSeries, $updItemsDiscount)
     * $updSeries: массив вида ($seriesId => array(данные для замещения в БД))
     * $updItemsDiscount: массив вида ($itemId => новове_значение_скидки)
     * @see    Catalog_Price_Import::parse()
     */
    protected function diffSeries($series)
    {
        if (!count($series)) {
            return array(array(), array());
        }

        $updSeries = array();
        $updItemsDiscount = array();

        $oSeries = new Catalog_Series();
        $oItems = new Catalog_Items();
        $oSeriesOptions = new Catalog_Series_Options();

        foreach ($series as $sId => $sInfo) {
            $sId = intval($sId);

            // Получаем данные из БД
            $seriesOld = $oSeries->getRow(
                'name, title, h1, dscr, kwrd, extra_charge, supplier_id',
                '`id` = ' . $sId
            );
            if (!$seriesOld) {
                continue;
            }
            $seriesOld['extra_charge'] = abs($seriesOld['extra_charge']);

            // Немного преобразуем данные из файла
            unset($sInfo['id']);
            if (isset($sInfo['extra_charge'])) {
                $sInfo['extra_charge'] = abs($sInfo['extra_charge']);
            }
            if (isset($sInfo['options'])) {
                $optionsNew = $sInfo['options'];
                unset($sInfo['options']);
            } else {
                $optionsNew = false;
            }

            // Сравниваем данные из файла с данными из БД
            $update = array();
            foreach ($sInfo as $fld => $val) {
                if (isset($seriesOld[$fld]) && trim((string)$val) !== trim((string)$seriesOld[$fld])) {
                    $update[$fld] = $val;
                }
            }
            if (count($update)) {
                $updSeries[$sId] = $update;
            }

            // Сравниваем опции серии
            if ($optionsNew) {
                $optionsOld = $oSeriesOptions->get(
                    'name, value',
                    '`series_id` = ' . $sId,
                    'order'
                );
                foreach ($optionsOld as &$o) {
                    unset($o['id']);
                }
                unset($o);
                if (serialize($optionsOld) != serialize($optionsNew)) {
                    $updSeries[$sId]['options'] = $optionsNew;
                }
            }

            if (isset($sInfo['discount'])) {
                // Устанавливаем скидку на товары серии
                $itemsIds = $oItems->getCol(
                    'id',
                    '`series_id` = ' . $sId . ' AND `discount` != ' . $sInfo['discount']
                );
                foreach ($itemsIds as $itemId) {
                    $updItemsDiscount[$itemId] = $sInfo['discount'];
                }
            }
        }

        return array($updSeries, $updItemsDiscount);
    }


    /** Находим разницу в данных по товарам из файла и в БД, определяем, что нужно изменить в базе
     * @param array $items Массив в данными по товарам из файла (из метода parse())
     * @return    array    массив вида ($itemId => array(данные для замещения в БД))
     * @see    Catalog_Price_Import::parse()
     */
    protected function diffItems($items)
    {
        if (!count($items)) {
            return array();
        }

        $oSeries = new Catalog_Series();
        $oItems = new Catalog_Items();

        // Получаем способ расчёта вход.цены/выход.цены/наценки для каждой серии
        $seriesIds = $oItems->getCol(
            'series_id',
            '`id` IN (' . implode(',', array_map('intval', array_keys($items))) . ')',
            '',
            0,
            '',
            '`series_id`'
        );
        if (count($seriesIds)) {
            $extraFormulas = $oSeries->getHash(
                'id, import_extra_formula',
                '`id` IN (' . implode(',', $seriesIds) . ')'
            );
        } else {
            $extraFormulas = array();
        }

        // Названия групп товаров (по сериям)
        $groupsNames = array();
        if (count($seriesIds)) {
            $oItemsGroups = new Catalog_Items_Groups();
            $series2cat = $oSeries->getHash(
                'id, category_id',
                '`id` IN (' . implode(',', $seriesIds) . ')'
            );
            $groupsByCats = array();
            foreach (array_unique($series2cat) as $cId) {
                $groupsByCats[$cId] = $oItemsGroups->getHash(
                    'id, name',
                    '`category_id` = ' . $cId,
                    'order'
                );
            }
            foreach ($series2cat as $sId => $cId) {
                $groupsNames[$sId] = $groupsByCats[$cId];
            }
        }

        // Материалы для всех товаров
        $matsByItems = array();
        $firstItem = reset($items);
        if (count($items) && is_array($firstItem) && isset($firstItem['materials'])) {
            $oItems2Materials = new Catalog_Items_2Materials();
            $tmp = $oItems2Materials->get(
                '*',
                '`item_id` IN (' . implode(',', array_keys($items)) . ')'
            );
            foreach ($tmp as $m) {
                // Для дальнейшего сравнения очень важно:
                // 1) Ключи массива - это ID материалов
                // 2) Значения - это price и currency именно в таком порядке
                $matsByItems[$m['item_id']][$m['material_id']] = array(
                    'price' => round(abs($m['price']), Catalog::PRICES_DECIMAL),
                    'currency' => $m['currency']
                );
            }
        }

        $updItems = array();

        foreach ($items as $iId => $iInfo) {
            $iId = intval($iId);

            // Получаем данные из БД
            $itemOld = $oItems->getRow(
                'name, text, art, size, volume, weight, group_id, series_id, currency, price, extra_charge, discount',
                '`id` = ' . $iId
            );
            if (!$itemOld) {
                continue;
            }
            $seriesId = $itemOld['series_id'];
            unset($itemOld['series_id']);

            $itemOld['volume'] = abs($itemOld['volume']);
            $itemOld['weight'] = abs($itemOld['weight']);
            $itemOld['price'] = round(abs($itemOld['price']), Catalog::PRICES_DECIMAL);
            $itemOld['extra_charge'] = abs($itemOld['extra_charge']);
            $itemOld['discount'] = abs($itemOld['discount']);

            $itemOld['group'] = isset($groupsNames[$seriesId][$itemOld['group_id']]) ? $groupsNames[$seriesId][$itemOld['group_id']] : '';
            unset($itemOld['group_id']);

            // Немного преобразуем данные из файла
            unset($iInfo['id']);
            if (isset($iInfo['volume'])) {
                $iInfo['volume'] = abs($iInfo['volume']);
            }
            if (isset($iInfo['weight'])) {
                $iInfo['weight'] = abs($iInfo['weight']);
            }
            if (isset($iInfo['extra_charge'])) {
                $iInfo['extra_charge'] = abs($iInfo['extra_charge']);
            }
            if (isset($iInfo['discount'])) {
                $iInfo['discount'] = abs($iInfo['discount']);
            }
            if (isset($iInfo['price_in'])) {
                $auCourse = Catalog_Series::usdCourse($seriesId);

                $iInfo['price_in'] = round(abs($iInfo['price_in']), Catalog::PRICES_DECIMAL);
                $iInfo['price_out'] = round(abs($iInfo['price_out']), Catalog::PRICES_DECIMAL);

                if (isset($extraFormulas[$seriesId]) && $extraFormulas[$seriesId] === Catalog_Series::IMPORT_FORMULA_EXTRA && $iInfo['price_in']) {
                    // Наценка зависит от вход. и выход. цен
                    $iInfo['extra_charge'] = abs(
                        round($iInfo['price_out'] / $iInfo['price_in'], Catalog::MULTIPLERS_DECIMAL)
                    );
                }
                $iInfo['price'] = $iInfo['price_in'];
                unset($iInfo['price_in'], $iInfo['price_out']);
            }

            if (isset($iInfo['materials'])) {
                $materialsNew = $iInfo['materials'];
                unset($iInfo['materials']);
            } else {
                $materialsNew = false;
            }

            // Сравниваем данные из файла с данными из БД
            $update = array();
            foreach ($iInfo as $fld => $val) {
                if (isset($itemOld[$fld]) && trim((string)$val) !== trim((string)$itemOld[$fld])) {
                    /*print $iId . '<br>';
                    print '\'' . $val . '\'' . '<br>';
                    print '\'' . $itemOld[$fld] . '\'' . '<br><br>';*/
                    $update[$fld] = $val;
                }
            }

            // Сравниваем материалы и цены на них
            if ($materialsNew) {
                $materialsNew = (array)$materialsNew;
                foreach ($materialsNew as &$m) {
                    $m['price'] = round(abs($m['price']), Catalog::PRICES_DECIMAL);
                }
                unset($m);

                $materialOld = isset($matsByItems[$iId]) ? $matsByItems[$iId] : array();
                ksort($materialsNew);
                ksort($materialOld);

                if (serialize($materialOld) != serialize($materialsNew)) {
                    //print serialize($materialOld) . '<br>' . serialize($materialsNew) . '<br><br>'; exit;
                    $update['materials'] = $materialsNew;
                }
            }

            if (count($update)) {
                $updItems[$iId] = $update;
            }
        }
        return $updItems;
    }
}
